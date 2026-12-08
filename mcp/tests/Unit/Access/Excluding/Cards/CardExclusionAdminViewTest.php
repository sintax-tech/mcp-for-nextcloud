<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Cards;

use OCA\Mcp\Access\Excluding\Cards\{CardExclusionRule, CardAdministrativeRule, CardExclusionAdminView};
use PHPUnit\Framework\TestCase;

/** Admin projection is a fixed metadata whitelist; no native content reader participates. */
final class CardExclusionAdminViewTest extends TestCase {
	/** @return void Admin sees only opaque rule identity, type, rule creation and number of rules. */
	public function testOpaqueMetadataContainsNoActorOrCardIdentity(): void {
		$rule = new CardExclusionRule(str_repeat('a', 32), 'alice-private', '79431', 1796120000);
		self::assertSame(['rules' => [['id' => str_repeat('a', 32), 'type' => 'deck.card.personal', 'rules' => 1, 'createdAt' => 1796120000]],
			'totalRules' => 1], (new CardExclusionAdminView())->project([$rule]));
		self::assertSame(['rules' => [], 'totalRules' => 0], (new CardExclusionAdminView())->project([]));
	}
	/** @return void Origin and effect are conveyed only by stable type, never by a UID, card ID or native content. */
	public function testAdministrativeCardRuleHasItsOwnOpaqueType(): void {
		$rule = new CardAdministrativeRule(str_repeat('b', 32), '79431', 1796120000);
		self::assertSame(['rules' => [['id' => str_repeat('b', 32), 'type' => 'deck.card', 'rules' => 1, 'createdAt' => 1796120000]],
			'totalRules' => 1], (new CardExclusionAdminView())->project([$rule]));
	}

}
