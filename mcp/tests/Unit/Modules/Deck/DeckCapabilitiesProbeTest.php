<?php

/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Deck;

use OCA\Mcp\AppInfo\Application;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Deck\DeckRegistration;
use OCA\Mcp\Modules\Deck\Integration\DeckCapabilities;
use OCP\App\IAppManager;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The unwired Deck probe answers the same condition as dependencies(), and only the registry catches a throw. */
final class DeckCapabilitiesProbeTest extends TestCase {
	private function apps(string $version): IAppManager {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willReturn($version);
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$apps->method('isEnabledForUser')->willReturn(true);
		return $apps;
	}

	public static function cells(): iterable {
		foreach ([[34, '1.18.5', true], [35, '1.19.0', true],
			[34, '1.18.4', false], [35, '', false], [34, '1.19.0', false], [35, '1.20.0', false],
			[36, '1.20.0', false], [35, '1.19.1', true]] as $cell) {
			yield $cell;
		}
	}

	#[DataProvider('cells')]
	public function testSupportsUsesTheDependenciesCondition(int $major, string $version, bool $expected): void {
		$cap = new DeckCapabilities($this->apps($version), $major, static fn (): bool => true);
		self::assertSame(['deck.dependencies', 'deck.comments', 'deck.comment-edit', 'deck.comment-delete', 'deck.members', 'deck.member-writes',
			'deck.archive-read', 'deck.trash-read', 'deck.trash-restore', 'deck.board-update', 'deck.stack-update', 'deck.stack-reorder', 'deck.board-clone', 'deck.label-compare', 'deck.label-align'], $cap->keys());
		self::assertSame($expected, $cap->dependencies());
		self::assertSame($expected, $cap->supports('deck.dependencies'));
		self::assertFalse($cap->supports('deck.unknown'));
	}

	public static function members(): iterable {
		foreach (['assignDependentCard', 'removeDependentCard', 'findDependenciesForCards', 'dependentCards'] as $member) {
			yield [$member];
		}
	}

	#[DataProvider('members')]
	public function testAMissingMemberIsFalseWithoutThrowing(string $missing): void {
		$cap = new DeckCapabilities($this->apps('1.18.5'), 34, static fn (string $class, string $member): bool => $member !== $missing);
		self::assertFalse($cap->supports('deck.dependencies'));
		self::assertFalse($cap->dependencies());
	}

	public function testAnUnknownKeyDoesNotAskTheCondition(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->expects(self::never())->method('getAppVersion');
		$cap = new DeckCapabilities($apps, 34, static fn (): bool => true);
		self::assertFalse($cap->supports('deck.other'));
	}

	/** @return void Comments require the supported Deck line and every native method. */
	public function testCommentCapabilityClosesForUnprovedMajorsVersionsOrMembers(): void {
		foreach ([[34, '1.18.5', true], [35, '1.19.0', true], [34, '1.18.4', false], [34, '1.17.9', false],
			[34, '1.19.0', false], [35, '1.20.0', false], [36, '1.19.0', false], [35, '', false]] as [$major, $version, $expected]) {
			$cap = new DeckCapabilities($this->apps($version), $major, static fn (): bool => true);
			self::assertSame($expected, $cap->supports('deck.comments'));
			self::assertSame($expected, $cap->supports('deck.comment-edit'));
			self::assertSame($expected, $cap->supports('deck.comment-delete'));
		}
		foreach (['create', 'getFormatted', 'getCommentsWithVerbForObjectSinceComment'] as $member) {
			$cap = new DeckCapabilities($this->apps('1.19.0'), 35, static fn (string $class, string $method): bool => $method !== $member);
			self::assertFalse($cap->supports('deck.comments'));
		}
		foreach (['update' => 'deck.comment-edit', 'delete' => 'deck.comment-delete'] as $method => $key) {
			$cap = new DeckCapabilities($this->apps('1.19.0'), 35, static fn (string $class, string $member): bool => $member !== $method);
			self::assertFalse($cap->supports($key));
			self::assertTrue($cap->supports('deck.comments'));
		}
		$disabled = $this->createMock(IAppManager::class);
		$disabled->method('getAppVersion')->willReturn('1.19.0');
		self::assertFalse((new DeckCapabilities($disabled, 35, static fn (): bool => true))->supports('deck.comments'));
	}

	public function testDependenciesStillThrowsTheSameException(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willThrowException(new \RuntimeException('version unavailable'));
		$cap = new DeckCapabilities($apps, 34);
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('version unavailable');
		$cap->dependencies();
	}

	public function testSupportsDoesNotCatchTheDependenciesException(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willThrowException(new \RuntimeException('version unavailable'));
		$cap = new DeckCapabilities($apps, 34);
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('version unavailable');
		$cap->supports('deck.dependencies');
	}

	/** @return void Membership reads and writes close independently, with an inspected reason for the affected tools. */
	public function testMembershipRequiresTheNativeAclAndAssignmentSurfaces(): void {
		$apps = $this->apps('1.19.4');
		$complete = new DeckCapabilities($apps, 35, static fn (): bool => true);
		self::assertTrue($complete->supports('deck.members'));
		self::assertTrue($complete->supports('deck.member-writes'));
		self::assertNull($complete->capabilityReason());
		foreach (['findUsers' => false, 'addAcl' => true, 'updateAcl' => true,
			'deleteAcl' => true, 'findByParticipant' => true] as $missing => $readRemains) {
			$probe = new DeckCapabilities($apps, 35, static fn (string $class, string $method): bool => $method !== $missing);
			self::assertSame($readRemains, $probe->supports('deck.members'));
			self::assertSame('deck_members_api', $probe->capabilityReason()['code']);
			self::assertSame(['share'], $probe->capabilityReason()['operations']);
			self::assertSame([...($readRemains ? [] : ['deck_list_members']), 'deck_add_member', 'deck_set_member_permissions', 'deck_remove_member'], $probe->capabilityReason()['tools']);
		}
	}

	/** @return void Stack absence detection is part of the write surface, not the read tool. */
	public function testMemberWritesRequireStackLookup(): void {
		$probe = new DeckCapabilities($this->apps('1.19.4'), 35,
			static fn (string $class, string $method): bool => $class !== \OCA\Deck\Db\StackMapper::class || $method !== 'find');
		self::assertTrue($probe->supports('deck.members'));
		self::assertFalse($probe->supports('deck.member-writes'));
	}

	/** @return void A capability failure only affects tools that need the missing native call. */
	public function testTrashCapabilitiesAndInspectorReason(): void {
		$apps = $this->apps('1.19.4');
		$probe = new DeckCapabilities($apps, 35, static fn (string $class, string $method): bool => $method !== 'getTrashRetention');
		self::assertTrue($probe->supports('deck.archive-read'));
		self::assertFalse($probe->supports('deck.trash-read'));
		self::assertFalse($probe->supports('deck.trash-restore'));
		self::assertTrue($probe->supports('deck.member-writes'));
		self::assertSame(['code' => 'deck_trash_api', 'operations' => [],
			'tools' => ['deck_list_deleted', 'deck_restore_item']], $probe->capabilityReason());
	}

	public function testBoardEditingCapabilityNamesExactUnavailableTools(): void {
		$probe = new DeckCapabilities($this->apps('1.19.4'), 35, static fn (string $class, string $member): bool => $member !== 'reorder');
		self::assertTrue($probe->supports('deck.board-update'));
		self::assertTrue($probe->supports('deck.stack-update'));
		self::assertFalse($probe->supports('deck.stack-reorder'));
		self::assertSame(['code' => 'deck_board_edit_api', 'operations' => [], 'tools' => ['deck_reorder_stacks']], $probe->capabilityReason());
	}

	/** @return void Unsupported clone effects disappear independently of board editing and grants. */
	public function testBoardCloneNamesTheUnavailableTool(): void {
		foreach (['clone', 'canCreate', 'findAllArchivedForStacks'] as $missing) {
			$probe = new DeckCapabilities($this->apps('1.19.4'), 35, static fn (string $class, string $name): bool => $name !== $missing);
			self::assertFalse($probe->supports('deck.board-clone'));
			self::assertTrue($probe->supports('deck.board-update'));
			self::assertSame(['code' => 'deck_board_clone_api', 'operations' => [], 'tools' => ['deck_clone_board']], $probe->capabilityReason());
		}
		$complete = new DeckCapabilities($this->apps('1.19.4'), 35, static fn (): bool => true);
		self::assertTrue($complete->supports('deck.board-clone'));
		foreach ([[34, '1.18.5', true], [35, '1.19.3', true], [34, '1.18.0', false], [35, '1.20.0', false]] as [$major, $version, $expected]) {
			$probe = new DeckCapabilities($this->apps($version), $major, static fn (): bool => true);
			self::assertSame($expected, $probe->supports('deck.board-clone'));
		}
	}

	/** @return void A missing native writer does not affect label comparison. */
	public function testAlignmentCapabilityNamesOnlyUnavailableOperations(): void {
		$probe = new DeckCapabilities($this->apps('1.19.4'), 35, static fn (string $class, string $method): bool =>
			$class !== \OCA\Deck\Service\LabelService::class || $method !== 'create');
		self::assertTrue($probe->supports('deck.label-compare'));
		self::assertFalse($probe->supports('deck.label-align'));
		self::assertSame(['code' => 'deck_label_alignment_api', 'operations' => [], 'tools' => ['deck_align_labels']], $probe->capabilityReason());
		$withoutFreshRead = new DeckCapabilities($this->apps('1.19.4'), 35, static fn (string $class, string $method): bool =>
			$class !== \OCA\Deck\Db\BoardMapper::class || $method !== 'findAllForUser');
		self::assertFalse($withoutFreshRead->supports('deck.label-compare'));
		self::assertFalse($withoutFreshRead->supports('deck.label-align'));
	}

	/** @return iterable<array{string}> Capability keys that must fail closed when Deck's version is unavailable. */
	public static function capabilityKeys(): iterable {
		yield 'dependencies' => ['deck.dependencies'];
		yield 'comments' => ['deck.comments'];
		yield 'comment edit' => ['deck.comment-edit'];
		yield 'comment delete' => ['deck.comment-delete'];
		yield 'members' => ['deck.members'];
		yield 'member writes' => ['deck.member-writes'];
		yield 'archive' => ['deck.archive-read'];
		yield 'trash' => ['deck.trash-read'];
		yield 'restore' => ['deck.trash-restore'];
		yield 'board clone' => ['deck.board-clone'];
	}

	/** @param string $key Capability key. @return void An app version exception is cached as a refusal. */
	#[DataProvider('capabilityKeys')]
	public function testTheRegistryClosesAThrowWithOneWarningAndNoMessage(string $key): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->expects(self::once())->method('getAppVersion')->willThrowException(new \RuntimeException('version unavailable'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning')->with('MCP capability probe failed: {probe}: {exception_class} (code {exception_code})', [
			'app' => 'mcp',
			'probe' => DeckCapabilities::class,
			'exception_class' => \RuntimeException::class, 'exception_code' => 0,
		]);
		$registry = new CapabilityRegistry([new DeckCapabilities($apps, 34)], $logger);
		self::assertFalse($registry->supports($key));
		self::assertFalse($registry->supports($key));
		self::assertFalse($registry->supports('deck.unknown'));
	}

	public function testAFailingLoggerStillLeavesTheRegistryFalse(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willThrowException(new \RuntimeException('version unavailable'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willThrowException(new \RuntimeException('log down'));
		$registry = new CapabilityRegistry([new DeckCapabilities($apps, 34)], $logger);
		self::assertFalse($registry->supports('deck.dependencies'));
	}

	public function testRegistrationNamesTheProbeAndIsNotAModule(): void {
		$registration = new DeckRegistration();
		$context = $this->createMock(IRegistrationContext::class);
		// Every composed port is explicit; neither added nor missing bindings pass silently.
		$registered = [];
		$context->method('registerService')->willReturnCallback(static function (string $name, callable $factory) use (&$registered): void { $registered[] = $name; });
		$registration->register($context);
		self::assertSame([
			\OCA\Mcp\Access\Grants\DeckMembershipAvailability::class,
			\OCA\Mcp\Modules\Deck\Integration\DeckServiceContext::class,
			\OCA\Mcp\Access\Excluding\Cards\CardProtections::class,
			\OCA\Mcp\Access\Excluding\Cards\CardProtectionCommands::class,
			\OCA\Mcp\Access\Excluding\Cards\CardProtectionUndo::class,
			\OCA\Mcp\Access\Excluding\Cards\CardRuleTransaction::class,
			\OCA\Mcp\Modules\Deck\Integration\PersonalCardCandidatesAdapter::class,
			\OCA\Mcp\Access\Excluding\Cards\CardNativeAdmission::class,
			\OCA\Mcp\Access\Excluding\Personal\PersonalCardCandidates::class,
			\OCA\Mcp\Modules\Deck\Integration\ParentBoards::class,
			\OCA\Mcp\Access\Excluding\DeckCollections::class,
			\OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface::class,
			\OCA\Mcp\Modules\Deck\Integration\AlignmentBoards::class,
			\OCA\Mcp\Modules\Deck\Integration\CardStatusGatewayInterface::class,
			\OCA\Mcp\Access\References\ReadableDeckCard::class,
			\OCA\Mcp\Platform\Meetings\MeetingDeckRead::class,
			\OCA\Mcp\Access\ResourceScope\DeckObjectScope::class,
			\OCA\Mcp\Access\ResourceScope\DeckScopeResources::class,
			\OCA\Mcp\Platform\MailCards\DeckCardCreate::class,
		], $registered);
		self::assertSame([DeckCapabilities::class], $registration->probes());
		self::assertNotContains(DeckRegistration::class, Application::MODULES);
	}
}
