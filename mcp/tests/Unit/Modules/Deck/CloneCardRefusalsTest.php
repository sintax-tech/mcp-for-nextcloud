<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use OCA\Deck\Db\Card;
use OCA\Deck\NoPermissionException;
use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardExclusionRule, CardRuleCodec, CardRuleConfig, CardRuleDocument, CardRuleEnforcement};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Cloning\CloneCardHandler;
use OCA\Mcp\Modules\Deck\Integration\{CardFormatter, DeckGatewayInterface, ParentBoards, ScopedDeckGateway};
use OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * deck_clone_card (#64) answers a protected original (personal and administrative), an original outside the Deck scope,
 * an original on a board not shared with the caller and a destination outside the scope with the very envelope of a
 * card or list that does not exist, and Deck's clone is never reached.
 */
final class CloneCardRefusalsTest extends TestCase {
	/** Board 1 is in alice's Deck scope; board 2 is not. A list belongs to board intdiv(id, 100). */
	private DeckGatewayInterface&MockObject $inner;

	/** @return void every hidden original reads exactly like a missing one, and nothing is cloned */
	public function testHiddenOriginalsAnswerLikeAMissingCard(): void {
		$missing = $this->clone(999, 150);
		self::assertTrue($missing['isError'] ?? false);
		foreach (['personal protection' => 70, 'administrative protection' => 80, 'outside the scope' => 50, 'board not shared' => 60] as $case => $cardId) {
			self::assertSame(json_encode($missing), json_encode($this->clone($cardId, 150)), $case);
		}
	}

	/** @return void a destination outside the scope reads exactly like a missing list, and nothing is cloned */
	public function testHiddenDestinationAnswersLikeAMissingList(): void {
		$missing = $this->clone(7, 99999);
		self::assertTrue($missing['isError'] ?? false);
		self::assertSame(json_encode($missing), json_encode($this->clone(7, 250)));
	}

	/**
	 * @param int $cardId original asked for
	 * @param int $stackId destination asked for
	 * @return array<string,mixed> the MCP result of the confirmed call
	 */
	private function clone(int $cardId, int $stackId): array {
		$gateway = $this->gateway();
		$handler = new CloneCardHandler($gateway, $this->createMock(LoggerInterface::class),
			new CardFormatter($this->createMock(IURLGenerator::class), $this->createMock(ITimeFactory::class), $this->createMock(IUserManager::class)),
			static fn (): bool => true);
		return $handler->handle(['cardId' => $cardId, 'stackId' => $stackId, 'confirm_shared' => true], 'alice');
	}

	/** @return ScopedDeckGateway the real scoped gateway over a native double */
	private function gateway(): ScopedDeckGateway {
		$this->inner = $this->createMock(DeckGatewayInterface::class);
		$this->inner->expects(self::never())->method('cloneCard');
		$this->inner->method('cardBoardId')->willReturnCallback(static fn (string $uid, int $id): int => match ($id) {
			7, 70, 80 => 1, 50 => 2, 60 => throw new NoPermissionException('not shared'), default => throw new DoesNotExistException('card'),
		});
		$this->inner->method('findCard')->willReturnCallback(static fn (string $uid, int $id): Card => match ($id) {
			// The protected and the out-of-scope cards exist natively: only the scoped gateway may hide them.
			7, 70, 80, 50 => new Card(['id' => $id, 'stackId' => $id === 50 ? 210 : 110, 'title' => 'Mestre', 'owner' => 'alice']),
			60 => throw new NoPermissionException('not shared'), default => throw new DoesNotExistException('card'),
		});
		$this->inner->method('stackOwnership')->willReturnCallback(static fn (string $uid, int $id): array => $id === 150
			? ['owner' => 'alice', 'ownerDisplayName' => 'Alice', 'name' => 'Destino'] : throw new DoesNotExistException('stack'));
		$parents = $this->createMock(ParentBoards::class);
		$parents->method('ofStack')->willReturnCallback(static fn (string $uid, int $id): int => $id === 99999 ? throw new DoesNotExistException('stack') : intdiv($id, 100));
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('scopeItems')->willReturn(['1']);
		$config = $this->createMock(IAppConfig::class);
		$config->method('hasKey')->willReturn(true);
		$config->method('getValueString')->willReturn((new CardRuleCodec())->encode(new CardRuleDocument(
			[new CardExclusionRule(str_repeat('a', 32), 'alice', '70', 1)], [new CardAdministrativeRule(str_repeat('b', 32), '80', 2)])));
		return new ScopedDeckGateway($this->inner, new BoardScope($policy, new NoCollectionExclusions(), new CardRuleEnforcement(new CardRuleConfig($config))), $parents);
	}
}
