<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardExclusionRule, CardRuleCodec, CardRuleConfig, CardRuleDocument, CardRuleEnforcement};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Deck\Checking\{BoardScope, DeckObjectBoards};
use OCA\Mcp\Modules\Deck\Integration\ParentBoards;
use OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** Item notification decisions use exact native identities and preserve unrelated explicit resources. */
final class CardObjectProtectionTest extends TestCase {
	/** @param bool $restricted Whether the complete card document has rules. @return DeckObjectBoards Real object gate. */
	private function objects(bool $restricted): DeckObjectBoards {
		$config = $this->createMock(IAppConfig::class); $config->method('hasKey')->willReturn($restricted);
		$config->method('getValueString')->willReturn((new CardRuleCodec())->encode(new CardRuleDocument(
			[new CardExclusionRule(str_repeat('a', 32), 'alice', '70', 1)], [new CardAdministrativeRule(str_repeat('b', 32), '80', 2)],
		)));
		$policy = $this->createMock(GrantPolicy::class); $policy->method('scopeItems')->willReturn(null);
		$parents = $this->createMock(ParentBoards::class); $parents->expects(self::never())->method('ofCard');
		return new DeckObjectBoards(new BoardScope($policy, new NoCollectionExclusions(), new CardRuleEnforcement(new CardRuleConfig($config))), $parents);
	}
	/** @return void No unknown or malformed Deck origin is guessed under an item rule. */
	public function testOpaqueOriginsAreAbsentUnderRulesButExplicitBoardSurvives(): void {
		$objects = $this->objects(true);
		self::assertFalse($objects->allows('alice', 'opaque', '70'));
		self::assertFalse($objects->allows('alice', 'card', '070'));
		self::assertTrue($objects->allows('alice', 'board', '7'));
	}
	/** @return void An account without item rules keeps legacy unknown-object behavior. */
	public function testUnknownOriginsRemainWhenThereAreNoRules(): void {
		self::assertTrue($this->objects(false)->allows('alice', 'opaque', 'not-an-id'));
	}
	/** @return void A personal ID denies only its actor; native move retains it and a copied card has a new ID. */
	public function testPersonalAdministrativeAndCopyIdentitiesAreIndependent(): void {
		$objects = $this->objects(true);
		self::assertFalse($objects->allows('alice', 'card', '70'));
		self::assertTrue($objects->allows('bob', 'card', '70'));
		self::assertFalse($objects->allows('bob', 'card', '80'));
		self::assertTrue($objects->allows('alice', 'card', '71'));
	}
}
