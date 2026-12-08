<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Cards;

use OCA\Mcp\Access\Excluding\Cards\CardRuleConfig;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Exact absence and current raw presence use the official config API, without Calendar storage or a fake UID. */
final class CardRuleConfigTest extends TestCase {
	/** @return void Absence is null; deletion uses deleteKey and never writes an empty string. */
	public function testMissingKeyAndRestorationOfAbsence(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('hasKey')->with('mcp', 'excluded_card_objects', null)->willReturn(false);
		$config->expects(self::never())->method('setValueString');
		$config->expects(self::once())->method('deleteKey')->with('mcp', 'excluded_card_objects');
		$store = new CardRuleConfig($config);
		self::assertNull($store->read()); $store->write(null);
	}

	/** @return void Failed native writes and invalid stored documents cannot be reported as a successful empty policy. */
	public function testInvalidReadAndUnavailableWriteAreRefused(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('hasKey')->willReturn(true); $config->method('getValueString')->willReturn('{}');
		$store = new CardRuleConfig($config);
		try { $store->read(); self::fail('Invalid policy read'); } catch (PolicyUnavailable) { self::assertTrue(true); }
		$config->method('setValueString')->willThrowException(new RuntimeException('private account'));
		$this->expectException(PolicyUnavailable::class);
		$store->write('{"v":1,"personal":[],"administrative":[]}');
	}
}
