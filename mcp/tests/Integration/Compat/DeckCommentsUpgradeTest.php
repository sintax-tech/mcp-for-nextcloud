<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Compat;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\DeckCommentsGrantFold;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCP\IConfig;
use OCP\Server;

/** Verifies the native Nextcloud repair step that upgrades MCP 1.6.0 Deck Full policies. */
final class DeckCommentsUpgradeTest extends IntegrationTestCase {
	/** @return void Explicit individual denials, unchanged group grants and the administrator's notice. */
	public function testDeckFullFromSixteen(): void {
		$before = UpgradeBaseline::forVersion('1.6.0')['deckComments'];
		$config = Server::get(IConfig::class);
		$policy = Server::get(GrantPolicy::class);
		$added = ['comments.read', 'comments.write'];
		self::assertContains(DeckCommentsGrantFold::ID, GrantFoldGate::applied($config) ?? []);
		self::assertNotContains('deck', Server::get(GrantFoldGate::class)->blocked());
		foreach ([DeckCommentsUpgradeFixture::FULL => '0', DeckCommentsUpgradeFixture::MEMBER => 'absent'] as $uid => $expected) {
			foreach (DeckCommentsUpgradeFixture::OLD_FULL as $operation) {
				self::assertTrue($policy->granted($uid, 'deck', $operation), "$uid/$operation");
			}
			foreach ($added as $operation) {
				self::assertSame('absent', $before[$uid][$operation]);
				self::assertFalse($policy->granted($uid, 'deck', $operation));
				self::assertSame($expected, $config->getUserValue($uid, 'mcp', 'grant_deck_' . $operation, 'absent'));
			}
		}
		$notice = Server::get(ReviewNoticeStore::class)->get(DeckCommentsGrantFold::NOTICE);
		self::assertSame(['items' => [
			['scope' => 'group', 'subject' => DeckCommentsUpgradeFixture::GROUP, 'operations' => $added],
			['scope' => 'user', 'subject' => DeckCommentsUpgradeFixture::FULL, 'operations' => $added],
		], 'total' => 2], $notice);
	}
}
