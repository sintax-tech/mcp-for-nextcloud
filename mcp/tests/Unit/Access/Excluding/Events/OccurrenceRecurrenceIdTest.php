<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Events;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Typed original occurrence identity, independent of display zone and moved DTSTART. */
final class OccurrenceRecurrenceIdTest extends TestCase {
	/** @return void an all-day civil date must never alias midnight DATE-TIME */
	public function testDateAndMidnightInstantRemainDistinct(): void {
		$date = OccurrenceRecurrenceId::date('20270315');
		$instant = OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-15T00:00:00Z'));
		self::assertNotSame($date->key(), $instant->key());
		self::assertSame('date:20270315', $date->key());
	}

	/** @return void equivalent instants normalize without changing the source ICS */
	public function testOffsetsAtTheSameInstantHaveOneIdentity(): void {
		$utc = OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-15T13:00:00Z'));
		$offset = OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-15T09:00:00-04:00'));
		self::assertSame($utc->key(), $offset->key());
		self::assertNotSame($utc->key(), OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-15T14:00:00Z'))->key());
	}

	/** @return iterable<string,array{string}> civil dates are exact, valid basic-format values */
	public static function invalidDates(): iterable {
		foreach (['20270229', '20271301', '20270010', '20270300', '2027-03-15', '20270315T000000Z', ' 20270315', ''] as $date) yield $date => [$date];
	}

	/** @param string $date malformed or normalized date @return void */
	#[DataProvider('invalidDates')]
	public function testInvalidDatesCannotCreateRules(string $date): void {
		$this->expectException(InvalidArgumentException::class);
		OccurrenceRecurrenceId::date($date);
	}
}
