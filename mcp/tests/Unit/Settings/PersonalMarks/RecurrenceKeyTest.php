<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Settings\PersonalMarks;

use InvalidArgumentException;
use OCA\Mcp\Settings\PersonalMarks\RecurrenceKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * UI-SC: the typed recurrence id key ('date:YYYYMMDD' or 'instant:YYYYMMDDTHHMMSSZ') is read back into the same
 * OccurrenceRecurrenceId by one parser, for the request and for the owner's list alike; anything else is refused.
 * Runs once EX-2c (OccurrenceRecurrenceId) is integrated.
 */
final class RecurrenceKeyTest extends TestCase {
	/**
	 * Exercise test both typed keys round trip.
	 * @return void No value is returned.
	 */
	public function testBothTypedKeysRoundTrip(): void {
		foreach (['date:20261215', 'instant:20261215T130000Z'] as $key) {
			$this->assertSame($key, RecurrenceKey::parse($key)->key());
		}
	}

	/** @return array<string, array{string}> */
	public static function malformed(): array {
		return ['empty' => [''], 'untyped' => ['20261215'], 'short date' => ['date:2026121'], 'impossible date' => ['date:20261332'],
			'local instant' => ['instant:20261215T130000'], 'impossible instant' => ['instant:20261215T250000Z'], 'trailing newline' => ["date:20261215\n"],
			'other type' => ['period:20261215']];
	}

	/**
	 * Exercise test any other value is refused.
	 * @param string $value Value whose public projection or refusal is inspected.
	 * @return void No value is returned.
	 */
	#[DataProvider('malformed')]
	public function testAnyOtherValueIsRefused(string $value): void {
		$this->expectException(InvalidArgumentException::class);
		RecurrenceKey::parse($value);
	}
}
