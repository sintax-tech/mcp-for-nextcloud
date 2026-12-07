<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\ResourceScope\Identity;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;
use OCA\Mcp\Access\ResourceScope\Identity\CompositeIdentity;
use OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies;
use OCA\Mcp\Db\ResourceScopeMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SC-0: the typed identity of each scope family. The three families saved since 1.1 keep the strict decimal ids of
 * contracts B.2 byte for byte, and no other family is admitted before its own ticket wires every consumer.
 */
final class ScopeFamiliesTest extends TestCase {
	public function testTheFamiliesKeepTheirOrderAndMailHasItsOwnTypedIdentity(): void {
		$this->assertSame(['files', 'calendar', 'tasks', 'deck', 'mail', 'tables', 'notes', 'talk'], ScopeFamilies::modules());
		$this->assertSame(ResourceScopeMapper::MODULES, ScopeFamilies::modules());
		foreach (['files', 'calendar', 'tasks', 'deck', 'tables', 'notes'] as $module) {
			$this->assertInstanceOf(DecimalIdentity::class, ScopeFamilies::for($module));
		}
		$this->assertInstanceOf(CompositeIdentity::class, ScopeFamilies::for('mail'));
		$this->assertTrue(ScopeFamilies::for('mail')->accepts('account:11'));
		$this->assertFalse(ScopeFamilies::for('mail')->accepts('11'));
		$this->assertTrue(ScopeFamilies::for('mail')->accepts('mailbox:11:12'));
		$this->assertFalse(ScopeFamilies::for('mail')->accepts('mailbox:11:012'));
	}

	/** @return array<string, array{string}> */
	public static function unknownModules(): array {
		return [
			'contacts' => ['contacts'], 'unknown-family' => ['unknown-family'], 'unknown' => ['not-a-module'],
			'empty' => [''], 'case' => ['Files'], 'padded' => ['files '], 'subscription' => ['subscription'],
		];
	}

	#[DataProvider('unknownModules')]
	public function testAnUnknownFamilyFailsClosed(string $module): void {
		$this->expectException(InvalidArgumentException::class);
		ScopeFamilies::for($module);
	}

	/** @return array<string, array{string}> */
	public static function acceptedIds(): array {
		return ['one' => ['1'], 'calendar' => ['11'], 'bigint max' => ['9223372036854775807']];
	}

	#[DataProvider('acceptedIds')]
	public function testDecimalIdsSavedBeforeStayValid(string $id): void {
		foreach (['files', 'calendar', 'tasks', 'deck', 'tables', 'notes'] as $module) {
			$this->assertTrue(ScopeFamilies::for($module)->accepts($id), "$module $id");
		}
	}

	/** @return array<string, array{string}> */
	public static function refusedIds(): array {
		return [
			'zero' => ['0'], 'leading zero' => ['01'], 'sign' => ['+1'], 'negative' => ['-1'], 'space' => [' 1'],
			'trailing newline' => ["1\n"], 'exponent' => ['1e3'], 'fraction' => ['1.0'], 'above bigint' => ['9223372036854775808'],
			'arabic digit' => ['١'], 'empty' => [''], 'nul' => ["1\0"], 'calendar subscription key' => ['subscription:5'],
			'talk token' => ['abc123de'], 'composite' => ['1:2'],
		];
	}

	#[DataProvider('refusedIds')]
	public function testEveryOtherShapeIsRefusedByTheDecimalFamilies(string $id): void {
		foreach (['files', 'calendar', 'tasks', 'deck', 'tables', 'notes'] as $module) {
			$this->assertFalse(ScopeFamilies::for($module)->accepts($id), $module);
		}
	}

	public function testDecimalIdsAreOrderedNumericallyNotAsText(): void {
		$ids = ['120', '9', '45', '9223372036854775807', '1'];
		usort($ids, ScopeFamilies::for('files')->compare(...));
		$this->assertSame(['1', '9', '45', '120', '9223372036854775807'], $ids);
	}
}
