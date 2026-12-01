<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use OCA\Deck\Db\{Board, Card};
use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardRuleCodec, CardRuleConfig, CardRuleDocument, CardRuleEnforcement};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Integration\{DeckGatewayInterface, ParentBoards, ScopedCards, ScopedDeckGateway};
use OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** One official config read serves the entire card/reference batch, never a whole-board deny. */
final class CardProtectionBatchTest extends TestCase {
	/** @param IAppConfig $config Counted native policy store. @return BoardScope Native board policy is unrestricted. */
	private function scope(IAppConfig $config): BoardScope {
		$policy = $this->createMock(GrantPolicy::class); $policy->method('scopeItems')->willReturn(null);
		return new BoardScope($policy, new NoCollectionExclusions(), new CardRuleEnforcement(new CardRuleConfig($config)));
	}
	/** @return string Official administrative rule with one protected native identity. */
	private function rules(): string {
		return (new CardRuleCodec())->encode(new CardRuleDocument([], [new CardAdministrativeRule(str_repeat('a', 32), '70', 1)]));
	}
	/** @return void No card or reference reloads policy or resolves content of the protected reference. */
	public function testCardAndReferenceBatchUsesOneConfigRead(): void {
		$config = $this->createMock(IAppConfig::class); $config->method('hasKey')->willReturn(true);
		$config->expects(self::once())->method('getValueString')->willReturn($this->rules());
		$parents = $this->createMock(ParentBoards::class); $parents->expects(self::never())->method('ofCard');
		$cards = array_map(static fn (int $id): Card => new Card(['id' => $id, 'dependentCards' => [70]]), range(70, 100));
		$kept = (new ScopedCards($this->scope($config), $parents))->cards('alice', $cards);
		self::assertCount(30, $kept);
		foreach ($kept as $card) { self::assertSame([], $card->getDependentCards()); }
	}
	/** @return void An item rule does not hide a board or prevent creation of another board. */
	public function testCardRulesDoNotChangeBoardRestrictionOrCreation(): void {
		$config = $this->createMock(IAppConfig::class); $config->expects(self::never())->method('getValueString');
		$scope = $this->scope($config);
		self::assertFalse($scope->restricted('alice')); self::assertTrue($scope->allows('alice', 7));
		$scope->assertMayCreateBoard('alice');
		$board = new Board(['id' => 7]);
		$inner = $this->createMock(DeckGatewayInterface::class);
		$inner->expects(self::once())->method('createBoard')->willReturn($board);
		$gateway = new ScopedDeckGateway($inner, $scope, $this->createMock(ParentBoards::class));
		self::assertSame($board, $gateway->createBoard('alice', 'Another board', 'ffffff'));
	}
}
