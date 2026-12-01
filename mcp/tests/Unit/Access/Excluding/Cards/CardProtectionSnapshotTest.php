<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\Excluding\Cards;

use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardExclusionRule, CardProtectionSnapshot, CardRuleCodec, CardRuleConfig, CardRuleDocument};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** Runtime snapshots only narrow access: personal actor isolation, administrative precedence and one read per operation. */
final class CardProtectionSnapshotTest extends TestCase {
	/** @return void One immutable batch never reloads by item and never crosses actors or copied native IDs. */
	public function testBatchSeparatesActorsAndAppliesAdministrativeDenial(): void {
		$raw = (new CardRuleCodec())->encode(new CardRuleDocument([new CardExclusionRule(str_repeat('a', 32), 'alice', '7', 1)], [new CardAdministrativeRule(str_repeat('b', 32), '8', 2)]));
		$config = $this->createMock(IAppConfig::class); $config->method('hasKey')->willReturn(true);
		$config->expects(self::once())->method('clearCache')->with(false);
		$config->expects(self::once())->method('getValueString')->willReturn($raw);
		$snapshot = CardProtectionSnapshot::fromConfig(new CardRuleConfig($config));
		self::assertTrue($snapshot->hasRules('alice')); self::assertTrue($snapshot->hasRules('bob'));
		self::assertTrue($snapshot->excludes('alice', '7')); self::assertFalse($snapshot->excludes('bob', '7'));
		self::assertTrue($snapshot->excludes('bob', '8')); self::assertFalse($snapshot->excludes('alice', '9'));
	}

	/** @return void An unreadable document can never yield an empty permissive snapshot. */
	public function testCorruptPolicyFailsClosed(): void {
		$config = $this->createMock(IAppConfig::class); $config->method('hasKey')->willReturn(true); $config->method('getValueString')->willReturn('{}');
		$this->expectException(PolicyUnavailable::class);
		CardProtectionSnapshot::fromConfig(new CardRuleConfig($config));
	}
}
