<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Integration\{DeckGatewayInterface, ParentBoards, ScopedDeckGateway};
use OCA\Mcp\Tests\Unit\Tools\Deck\DeckTestModule;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\{IURLGenerator, IUser, IUserManager};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/** The real preview and confirmed handler share one board policy, without making board existence an oracle. */
final class CreateBoardPreviewScopeTest extends TestCase {
	/** @return iterable<string,array{list<string>}> A chosen board and no chosen boards are both restrictive. */
	public static function restrictedScopes(): iterable {
		yield 'no boards selected' => [[]];
		yield 'one board selected' => [['7']];
	}

	/** @param list<string> $items Allowed existing identities never authorize a new board. @return void Both public phases return the same generic refusal and never call native creation. */
	#[DataProvider('restrictedScopes')]
	public function testRestrictedPreviewIsRefusedExactlyLikeTheConfirmedWrite(array $items): void {
		$registry = $this->registry($items, true);
		$args = ['title' => 'New board', 'color' => 'abcdef'];
		$preview = $registry->call('deck_create_board', $args, 'alice');
		$confirmed = $registry->call('deck_create_board', $args + ['confirm' => true], 'alice');
		self::assertTrue($confirmed['isError']);
		self::assertSame(['content' => [['type' => 'text', 'text' => 'Your administrator limited MCP to chosen Deck boards, so it cannot create a new board.']], 'isError' => true], $confirmed);
		self::assertSame($confirmed, $preview, 'A valid restrictive preview is the same refusal, never an admitted plan or a protocol error');
	}

	/** @return void Existing unrestricted callers retain a read-only board preview without native lookups or writes. */
	public function testUnrestrictedPreviewRemainsAdmitted(): void {
		$reply = $this->registry(null)->call('deck_create_board', ['title' => 'New board', 'color' => 'abcdef'], 'alice');
		self::assertFalse($reply['isError'] ?? false);
		self::assertSame('deck_create_board', $reply['structuredContent']['action']);
		self::assertTrue($reply['structuredContent']['requiresConfirmation']);
		self::assertSame('New board', $reply['structuredContent']['board']['title']);
	}

	/** @return void A scope lookup failure remains unavailable and cannot be interpreted as unrestricted. */
	public function testUnreadablePolicyDoesNotAdmitAPreview(): void {
		$this->expectException(PolicyUnavailable::class);
		$this->registry(new PolicyUnavailable('Scope unavailable'))->call('deck_create_board', ['title' => 'New board'], 'alice');
	}

	/** @param list<string>|null|PolicyUnavailable $items Policy result. @param bool $confirm Whether the existing handler reads owned boards before its guarded write. @return ToolRegistry Actual catalog, preview, handler and scoped gateway over native-boundary doubles. */
	private function registry(array|null|PolicyUnavailable $items, bool $confirm = false): ToolRegistry {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('grantedAny')->willReturn(true);
		$read = $policy->method('scopeItems')->with('alice', 'deck');
		$items instanceof PolicyUnavailable ? $read->willThrowException($items) : $read->willReturn($items);
		$scope = new BoardScope($policy, new \OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions(), new NoCardProtections($this));
		$inner = $this->createMock(DeckGatewayInterface::class);
		$inner->expects(self::never())->method('createBoard');
		$inner->expects($confirm ? self::once() : self::never())->method('ownedBoards')->willReturn([]);
		$parents = $this->createMock(ParentBoards::class);
		$parents->expects(self::never())->method(self::anything());
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('getDisplayName')->willReturn('Alice');
		$users->method('get')->with('alice')->willReturn($user);
		$logger = $this->createMock(LoggerInterface::class);
		$module = DeckTestModule::build($this->createMock(ContainerInterface::class), $apps, $logger,
			$this->createMock(IURLGenerator::class), $this->createMock(ITimeFactory::class), $users, boardScope: $scope);
		DeckTestModule::setGateway($module, new ScopedDeckGateway($inner, $scope, $parents));
		return new ToolRegistry([$module], $policy, $apps, $users, $logger);
	}
}
