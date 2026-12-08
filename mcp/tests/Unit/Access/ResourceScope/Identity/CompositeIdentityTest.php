<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\ResourceScope\Identity;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Identity\CompositeIdentity;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Mail scope names whole accounts and exact native account/mailbox pairs. */
final class CompositeIdentityTest extends TestCase {
	/** @return iterable<string, array{string, bool}> canonical and ambiguous identity spellings */
	public static function ids(): iterable {
		foreach (['account:1', 'account:42', 'account:9223372036854775807', 'mailbox:1:2'] as $id) {
			yield $id => [$id, true];
		}
		foreach (['', '1', '0', 'account:', 'account:0', 'account:01', 'account:+1', 'account:-1', 'account:1e2',
			'account:1.0', 'account:9223372036854775808', 'account:١', 'Account:1', ' account:1', "account:1\n",
			"account:1\0", 'account:1:2', 'account:*', 'account:alice@example.com', 'mailbox:1:0', 'mailbox:1:02'] as $id) {
			yield 'refuse ' . bin2hex($id) => [$id, false];
		}
	}

	/** @return void nothing is trimmed, case-folded or cast */
	#[DataProvider('ids')]
	public function testOnlyCanonicalCollectionFormsAreAccepted(string $id, bool $accepted): void {
		self::assertSame($accepted, (new CompositeIdentity())->accepts($id));
	}

	/** @return void numeric ordering works above the range at which floating-point ids lose identity */
	public function testOrderIsNumericAndDoesNotChangeTheOlderDecimalIdentity(): void {
		$ids = ['account:9007199254740993', 'account:12', 'account:2', 'account:9007199254740992'];
		usort($ids, (new CompositeIdentity())->compare(...));
		self::assertSame(['account:2', 'account:12', 'account:9007199254740992', 'account:9007199254740993'], $ids);
		self::assertSame('account:42', CompositeIdentity::account('42'));
		self::assertTrue((new DecimalIdentity())->accepts('42'));
		self::assertFalse((new DecimalIdentity())->accepts('account:42'));
	}

	/** @return void a malformed component cannot be repaired into an accepted account */
	public function testBuildingAnIdentityDoesNotNormalizeTheComponent(): void {
		$this->expectException(InvalidArgumentException::class);
		CompositeIdentity::account('042');
	}

	/** @return void comparison never treats a malformed identity as equal to an account */
	public function testComparisonRejectsMalformedMailboxIds(): void {
		$this->expectException(InvalidArgumentException::class);
		(new CompositeIdentity())->compare('account:1', 'mailbox:1:02');
	}
}
