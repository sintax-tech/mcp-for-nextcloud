<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\Excluding\Cards;

use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardExclusionRule, CardProtectionReadProvider, CardRuleCodec, CardRuleConfig, CardRuleDocument};
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\PolicyStateMapper;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** The card participant projects a complete local snapshot without another engine or native content dependency. */
final class CardProtectionReadProviderTest extends TestCase {
	/** @return void Admin rows stay opaque; only the owner gets card IDs, and status contains every requested key. */
	public function testLocalSnapshotSeparatesOwnerAndAdminViews(): void {
		$codec = new CardRuleCodec();
		$raw = $codec->encode(new CardRuleDocument([
			new CardExclusionRule(str_repeat('a', 32), 'alice', '7', 1),
			new CardExclusionRule(str_repeat('b', 32), 'bob', '8', 2),
		], [new CardAdministrativeRule(str_repeat('c', 32), '7', 3)]));
		$config = $this->createMock(IAppConfig::class); $config->method('hasKey')->willReturn(true);
		$config->expects(self::once())->method('clearCache')->with(false);
		$config->expects(self::once())->method('getValueString')->willReturn($raw);
		$state = $this->createMock(PolicyStateMapper::class); $state->expects(self::once())->method('state')->willReturn(['revision' => '9']);
		$provider = new CardProtectionReadProvider(new CardRuleConfig($config), $state);
		self::assertSame('card', $provider->family());
		$view = $provider->snapshot('alice', [PersonalMarkTarget::card('7'), PersonalMarkTarget::card('8'), PersonalMarkTarget::card('9')]);
		self::assertSame('9', $view['revision']); self::assertCount(3, $view['entries']);
		foreach ($view['entries'] as $entry) { self::assertSame(['id', 'type', 'rules', 'createdAt'], array_keys($entry)); }
		self::assertSame([['id' => str_repeat('a', 32), 'kind' => 'card', 'createdAt' => 1, 'cardId' => '7']], $view['marks']);
		self::assertSame([
			'deck.card:7' => ['markedByYou' => true, 'protectedByAdministrator' => true],
			'deck.card:8' => ['markedByYou' => false, 'protectedByAdministrator' => false],
			'deck.card:9' => ['markedByYou' => false, 'protectedByAdministrator' => false],
		], $view['status']);
	}

	/** @return void Invalid targets and limits fail before reading any local store. */
	public function testBoundsAndForeignTargetsAreRejectedBeforeReading(): void {
		foreach ([[new \stdClass()], array_fill(0, 51, PersonalMarkTarget::card('7'))] as $targets) {
			$config = $this->createMock(IAppConfig::class); $config->expects(self::never())->method('clearCache');
			$provider = new CardProtectionReadProvider(new CardRuleConfig($config), $this->createMock(PolicyStateMapper::class));
			try { $provider->snapshot('alice', $targets); self::fail('Invalid target reached policy'); }
			catch (PolicyUnavailable) { self::assertTrue(true); }
		}
	}
}
