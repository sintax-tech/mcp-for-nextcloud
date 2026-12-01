<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Locating\OccurrenceId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** One typed identity comparison serves locating, listing and collision exclusion. */
final class OccurrenceIdComparisonTest extends TestCase {
	/** @return iterable<string, array{string, string, bool}> Civil DATE and original instants, independent of property spelling and timezone representation. */
	public static function pairs(): iterable {
		yield 'same DATE' => ['DTSTART;VALUE=DATE:20260330', 'RECURRENCE-ID;VALUE=DATE:20260330', true];
		yield 'different DATE' => ['DTSTART;VALUE=DATE:20260330', 'RECURRENCE-ID;VALUE=DATE:20260331', false];
		yield 'DATE is not DATE-TIME' => ['DTSTART;VALUE=DATE:20260330', 'RECURRENCE-ID:20260330T000000Z', false];
		yield 'equivalent UTC and TZID after DST' => ['DTSTART:20260330T070000Z', 'RECURRENCE-ID;TZID=Europe/Berlin:20260330T090000', true];
		yield 'same civil clock is a different instant' => ['DTSTART:20260330T090000Z', 'RECURRENCE-ID;TZID=Europe/Berlin:20260330T090000', false];
		yield 'floating uses native UTC default' => ['DTSTART:20260330T090000', 'RECURRENCE-ID:20260330T090000Z', true];
	}

	/** @param string $left Original DTSTART spelling. @param string $right Imported RID spelling. @param bool $same Native typed identity equality. @return void Symmetric result preserves types and instants without normalizing stored properties. */
	#[DataProvider('pairs')]
	public function testSharedComparator(string $left, string $right, bool $same): void {
		$calendar = Reader::read(str_replace("\n", "\r\n", "BEGIN:VCALENDAR\nVERSION:2.0\nBEGIN:VEVENT\nUID:compare\n$left\n$right\nEND:VEVENT\nEND:VCALENDAR\n"));
		$a = $calendar->VEVENT->DTSTART; $b = $calendar->VEVENT->{'RECURRENCE-ID'};
		$before = $calendar->serialize();
		self::assertSame($same, OccurrenceId::sameIdentity($a, $b));
		self::assertSame($same, OccurrenceId::sameIdentity($b, $a));
		self::assertSame($before, $calendar->serialize());
	}
}
