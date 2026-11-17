<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Locating\EventExpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Node;
use Sabre\VObject\Reader;

/**
 * The recurrence patterns #43 asks for, read and expanded by the Sabre VObject that server 34.0.4 and 35.0.1 ship.
 * Expected starts were checked by hand; two cases pin native limits the contract has to respect instead of
 * working around: Sabre's EventIterator lets RDATE replace RRULE and reads only the first RDATE property.
 */
final class RecurrencePatternsTest extends TestCase {
	/** Pattern corpus with hand-checked UTC starts. */
	private const CORPUS = __DIR__ . '/../../../fixtures/calendar-recurrence-patterns.json';

	/** @return iterable<string, array{array{covers: list<string>, ics: list<string>, window: array{string, string}, starts: list<string>, nativeLimit?: bool}}> one corpus case per row */
	public static function cases(): iterable {
		$corpus = json_decode((string)file_get_contents(self::CORPUS), true, 512, JSON_THROW_ON_ERROR);
		foreach ($corpus['cases'] as $id => $case) {
			yield $id => [$case];
		}
	}

	/**
	 * @param array{covers: list<string>, ics: list<string>, window: array{string, string}, starts: list<string>, nativeLimit?: bool} $case corpus case
	 * @return void the object is valid for Sabre and expands to exactly the expected UTC starts
	 */
	#[DataProvider('cases')]
	public function testSabreExpandsEveryPatternAsExpected(array $case): void {
		$calendar = $this->read($case['ics']);
		$errors = array_filter($calendar->validate(), static fn (array $warning): bool => $warning['level'] >= 2);
		self::assertSame([], array_map(static fn (array $warning): string => $warning['message'], $errors));
		self::assertSame($case['starts'], $this->starts($calendar, $case['window']));
	}

	/**
	 * @return void the corpus names every pattern #43 asks for, so a removed case is noticed
	 */
	public function testCorpusCoversEveryRequestedPattern(): void {
		$covered = implode("\n", array_merge(...array_values(array_map(static fn (array $row): array => $row[0]['covers'], iterator_to_array(self::cases())))));
		foreach ([
			'FREQ=DAILY', 'FREQ=WEEKLY', 'FREQ=MONTHLY', 'FREQ=YEARLY', 'COUNT', 'UNTIL date-time', 'UNTIL date',
			'BYDAY one day', 'BYDAY several days', 'BYDAY ordinal', 'INTERVAL=2', 'INTERVAL=3', 'RDATE', 'EXDATE',
			'VALUE=DATE', 'TZID with DST', 'external client series', 'moved override', 'cancelled override',
		] as $pattern) {
			self::assertStringContainsString($pattern, $covered);
		}
	}

	/**
	 * @return void an imported series survives a Sabre read and serialize unchanged: unknown, IANA and X-
	 *              properties, alarms, attendees, SEQUENCE and both overrides keep their exact content lines (Sabre
	 *              only folds lines longer than 75 octets, as RFC 5545 section 3.1 asks)
	 */
	public function testImportedSeriesRoundTripsThroughSabre(): void {
		$lines = iterator_to_array(self::cases())['imported-series'][0]['ics'];
		$serialized = $this->read($lines)->serialize();
		self::assertSame(implode("\r\n", $lines) . "\r\n", str_replace("\r\n ", '', $serialized));
	}

	/**
	 * @return void Sabre matches an override by the instant of RECURRENCE-ID, so an equivalent instant in UTC or
	 *              another TZID replaces the occurrence, while a DATE identity on a timed series matches nothing
	 *              and leaves the original occurrence in place next to a stray one
	 */
	public function testOverrideIdentityIsMatchedByInstantAndValueType(): void {
		$expected = ['2026-12-02T12:00:00Z', '2026-12-09T18:00:00Z', '2026-12-16T12:00:00Z'];
		foreach (['RECURRENCE-ID;TZID=America/Sao_Paulo:20261209T090000', 'RECURRENCE-ID:20261209T120000Z', 'RECURRENCE-ID;TZID=Europe/Berlin:20261209T130000'] as $identity) {
			self::assertSame($expected, $this->starts($this->overridden($identity), ['2026-11-01T00:00:00Z', '2027-01-01T00:00:00Z']), $identity);
		}
		self::assertSame(
			['2026-12-02T12:00:00Z', '2026-12-09T12:00:00Z', '2026-12-09T18:00:00Z', '2026-12-16T12:00:00Z'],
			$this->starts($this->overridden('RECURRENCE-ID;VALUE=DATE:20261209'), ['2026-11-01T00:00:00Z', '2027-01-01T00:00:00Z']),
		);
	}

	/**
	 * @param string $identity RECURRENCE-ID line of the override
	 * @return VCalendar a weekly timed series of three with one override moved to 15:00 local time
	 */
	private function overridden(string $identity): VCalendar {
		return $this->read([
			'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//MCP for Cloud//recurrence contract//EN',
			'BEGIN:VEVENT', 'UID:rc-identity', 'DTSTAMP:20261117T120000Z',
			'DTSTART;TZID=America/Sao_Paulo:20261202T090000', 'DTEND;TZID=America/Sao_Paulo:20261202T100000',
			'SUMMARY:Series', 'RRULE:FREQ=WEEKLY;COUNT=3', 'END:VEVENT',
			'BEGIN:VEVENT', 'UID:rc-identity', 'DTSTAMP:20261117T120000Z', $identity,
			'DTSTART;TZID=America/Sao_Paulo:20261209T150000', 'DTEND;TZID=America/Sao_Paulo:20261209T160000',
			'SUMMARY:Moved', 'END:VEVENT', 'END:VCALENDAR',
		]);
	}

	/**
	 * @param list<string> $lines iCalendar lines without line endings
	 * @return VCalendar the parsed calendar
	 */
	private function read(array $lines): VCalendar {
		$calendar = Reader::read(implode("\r\n", $lines) . "\r\n", Reader::OPTION_FORGIVING);
		self::assertInstanceOf(VCalendar::class, $calendar);
		self::assertInstanceOf(Node::class, $calendar->VEVENT);
		return $calendar;
	}

	/**
	 * @param VCalendar $calendar parsed calendar
	 * @param array{string, string} $window inclusive start and exclusive end, ISO 8601 UTC
	 * @return list<string> occurrence starts in UTC, as the existing listing expands them
	 */
	private function starts(VCalendar $calendar, array $window): array {
		$utc = new DateTimeZone('UTC');
		$occurrences = (new EventExpander())->occurrences($calendar, new DateTimeImmutable($window[0]), new DateTimeImmutable($window[1]));
		return array_map(static fn (array $occurrence): string => $occurrence['start']->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'), $occurrences);
	}
}
