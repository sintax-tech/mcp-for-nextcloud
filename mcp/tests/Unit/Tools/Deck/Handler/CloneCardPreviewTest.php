<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Deck\Handler;

use OCA\Deck\Db\Assignment;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\Label;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Deck\DeckModule;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Integration\DeckLabelCatalog;
use OCA\Mcp\Modules\Deck\Presentation\DeckCloneMessages;
use OCA\Mcp\Tests\Unit\Tools\Deck\DeckTestHelpers;
use OCA\Mcp\Tests\Unit\Tools\Deck\DeckTestModule;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

require_once __DIR__ . '/../Stubs/deck_stubs.php';

/**
 * The deck_clone_card plan (#64): what Deck copies and not, the labels it creates on another board, the owner the copy
 * keeps, the two writes, and the permissions refused before anything; it writes nothing.
 */
final class CloneCardPreviewTest extends TestCase {
	use DeckTestHelpers;

	/** @var list<string> deck operations alice holds */
	private array $granted = ['create', 'edit', 'labels'];

	/** A colored, labelled card of pedro copied to another board names everything the copy gets and misses. */
	public function testPlanNamesCopiesOmissionsLabelsOwnerAndTwoWrites(): void {
		$gateway = $this->gateway(['owner' => 'pedro', 'color' => 'ff0000', 'labels' => ['Mestre', 'Novo'], 'assignees' => ['bob']],
			['boardId' => 2, 'labels' => [['id' => 5, 'boardId' => 2, 'title' => 'Mestre', 'color' => '00ff00']], 'manage' => true]);
		$this->expectNoWrite($gateway);
		$plan = $this->module($gateway)->preview('deck_clone_card', ['cardId' => 7, 'stackId' => 20], 'alice');
		self::assertSame(['Mestre', 'Novo'], $plan['card']['labels']);
		self::assertSame(['Novo'], $plan['labelsCreated']);
		self::assertFalse($plan['labelsNeedManage']);
		self::assertTrue($plan['crossBoard']);
		self::assertTrue($plan['foreignOwner']);
		self::assertSame('Paulo Exemplo', $plan['card']['ownerDisplayName']);
		self::assertTrue($plan['colorStep']);
		self::assertSame(DeckCloneMessages::noRollback(), $plan['warning']);
		$body = (string)$this->module($gateway)->renderPlan('deck_clone_card', $plan);
		foreach ([DeckCloneMessages::notCopied(), DeckCloneMessages::noRollback(), DeckCloneMessages::foreignOwner('Paulo Exemplo'), 'Novo', 'color ff0000'] as $text) {
			self::assertStringContainsString($text, $body);
		}
	}

	/** Without manage on the destination board, the plan says Deck copies no label there. */
	public function testPlanWarnsWhenTheDestinationBoardCannotBeManaged(): void {
		$gateway = $this->gateway(['labels' => ['Mestre']], ['boardId' => 2, 'labels' => [], 'manage' => false]);
		$plan = $this->module($gateway)->preview('deck_clone_card', ['cardId' => 7, 'stackId' => 20], 'alice');
		self::assertTrue($plan['labelsNeedManage']);
		self::assertSame([], $plan['labelsCreated']);
		self::assertStringContainsString(DeckCloneMessages::labelsNeedManage(), (string)$this->module($gateway)->renderPlan('deck_clone_card', $plan));
	}

	/** A plain card of alice in the same list is one write, with no color, label or owner lines. */
	public function testPlainCardIsASingleWrite(): void {
		$gateway = $this->gateway([], null);
		$gateway->expects(self::never())->method('boardLabels');
		$plan = $this->module($gateway)->preview('deck_clone_card', ['cardId' => 7], 'alice');
		self::assertTrue($plan['sameList']);
		self::assertFalse($plan['colorStep']);
		self::assertArrayNotHasKey('warning', $plan);
		self::assertSame(DeckCloneMessages::planWithoutColor(), $plan['message']);
		self::assertStringNotContainsString(DeckCloneMessages::noRollback(), (string)$this->module($gateway)->renderPlan('deck_clone_card', $plan));
	}

	/** A template board shared read-only is a valid origin: the plan reads it without asking edit on it. */
	public function testReadOnlyOriginIsPlanned(): void {
		$gateway = $this->gateway([], null, readOnlyOrigin: true);
		$plan = $this->module($gateway)->preview('deck_clone_card', ['cardId' => 7, 'stackId' => 20], 'alice');
		self::assertSame(['board' => 'Modelos', 'owner' => 'pedro', 'ownerDisplayName' => 'Paulo Exemplo', 'shared' => true],
			array_intersect_key($plan['origin'], array_flip(['board', 'owner', 'ownerDisplayName', 'shared'])));
		self::assertSame([], $plan['shared'], 'only the destination is written, so only it can ask for a confirmation');
	}

	/** @return iterable<string,array{array<string,mixed>,list<string>,string}> original, grants and refusal */
	public static function missingGrants(): iterable {
		yield 'labels' => [['labels' => ['A']], ['create', 'edit'], DeckCloneMessages::labelsNeedGrant()];
		yield 'color' => [['color' => 'ff0000'], ['create', 'labels'], DeckCloneMessages::colorNeedsGrant()];
	}

	/**
	 * @param array<string,mixed> $original the original card
	 * @param list<string> $granted operations held
	 * @param string $refusal expected text
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('missingGrants')]
	public function testMissingPermissionRefusesThePlan(array $original, array $granted, string $refusal): void {
		$this->granted = $granted;
		$gateway = $this->gateway($original, ['boardId' => 1, 'labels' => [], 'manage' => true]);
		try {
			$this->module($gateway)->preview('deck_clone_card', ['cardId' => 7, 'stackId' => 20], 'alice');
			self::fail('the plan was offered without the permission');
		} catch (\Throwable $refusal2) {
			self::assertSame($refusal, $refusal2->getMessage());
		}
	}

	/**
	 * @param array<string,mixed> $original fields of the original
	 * @param array<string,mixed>|null $target what stackLabels answers for the destination
	 * @param bool $readOnlyOrigin whether the board of the original refuses edit (Deck's NoPermission on its list)
	 * @return DeckGatewayInterface&MockObject the gateway
	 */
	private function gateway(array $original, ?array $target, bool $readOnlyOrigin = false): DeckGatewayInterface&MockObject {
		if ($readOnlyOrigin) {
			$gateway = $this->createMock(DeckGatewayInterface::class);
			$gateway->method('stackOwnership')->willReturnCallback(fn (string $uid, int $stackId): array => $stackId === 10
				? throw new \OCA\Deck\NoPermissionException('read only') : $this->ownershipOf('alice'));
			$gateway->method('cardOwnership')->willThrowException(new \OCA\Deck\NoPermissionException('read only'));
		} else {
			$gateway = $this->gatewayOwnedBy('alice');
		}
		$gateway->method('findCard')->willReturn($this->card(['id' => 7, 'stackId' => 10, 'title' => 'Mestre', 'owner' => $original['owner'] ?? 'alice',
			'color' => $original['color'] ?? null,
			'labels' => array_map(static fn (string $t): Label => new Label(['title' => $t, 'color' => '00ff00']), $original['labels'] ?? []),
			'assignedUsers' => array_map(static fn (string $u): Assignment => new Assignment(['participant' => $u]), $original['assignees'] ?? [])]));
		$gateway->method('cardBoardId')->willReturn(1);
		$gateway->method('listBoards')->willReturn([new \OCA\Deck\Db\Board(['id' => 1, 'title' => 'Modelos', 'owner' => 'pedro'])]);
		if ($target !== null) {
			$catalog = $this->createMock(DeckLabelCatalog::class);
			$catalog->method('stackLabels')->willReturn($target);
			$gateway->method('boardLabels')->willReturn($catalog);
		}
		return $gateway;
	}

	/** @param DeckGatewayInterface&MockObject $gateway the gateway that must stay untouched */
	private function expectNoWrite(DeckGatewayInterface&MockObject $gateway): void {
		foreach (['cloneCard', 'updateCard', 'createCard', 'moveCard', 'deleteCard'] as $write) {
			$gateway->expects(self::never())->method($write);
		}
	}

	/**
	 * @param DeckGatewayInterface $gateway gateway of the module
	 * @return DeckModule the module with alice's grants and display names
	 */
	private function module(DeckGatewayInterface $gateway): DeckModule {
		$policy = new class($this) extends GrantPolicy {
			public function __construct(private CloneCardPreviewTest $test) {}
			public function granted(string $uid, string $module, string $operation): bool { return in_array($operation, $this->test->held(), true); }
		};
		$native = $this->createMock(ContainerInterface::class);
		$native->method('has')->willReturnCallback(static fn (string $id): bool => $id === GrantPolicy::class);
		$native->method('get')->willReturnCallback(static fn (string $id): object => $id === GrantPolicy::class ? $policy : throw new \LogicException($id));
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function (string $uid): ?IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getDisplayName')->willReturn(['pedro' => 'Paulo Exemplo', 'bob' => 'Bob'][$uid] ?? $uid);
			return $user;
		});
		$module = DeckTestModule::build($native, $apps, $this->createMock(LoggerInterface::class), $this->createMock(IURLGenerator::class),
			$this->createMock(ITimeFactory::class), $users);
		DeckTestModule::setGateway($module, $gateway);
		return $module;
	}

	/** @return list<string> deck operations alice holds now */
	public function held(): array {
		return $this->granted;
	}
}
