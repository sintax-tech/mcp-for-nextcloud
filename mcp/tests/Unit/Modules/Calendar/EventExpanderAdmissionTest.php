<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\EventExpander;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\{Reader, Settings};
use UnexpectedValueException;

/** Optional generic admission precedes accumulation; native expansion without it retains its current UTC behavior. */
final class EventExpanderAdmissionTest extends TestCase {
	/** @return void Rejected native occurrences never accumulate or consume the public 500-occurrence limit. */
	public function testPredicateRunsBeforeTheVisibleOccurrenceLimit(): void {
		$calendar = $this->calendar('RRULE:FREQ=HOURLY;COUNT=501');
		$seen = 0;
		$items = (new EventExpander())->occurrences($calendar, new DateTimeImmutable('2026-01-01T00:00:00Z'),
			new DateTimeImmutable('2026-02-01T00:00:00Z'), null, static function (VEvent $event) use (&$seen): bool { return ++$seen > 500; });
		self::assertSame(501, $seen);
		self::assertCount(1, $items);
		$this->expectException(CalendarException::class);
		(new EventExpander())->occurrences($calendar, new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-02-01T00:00:00Z'));
	}

	/** @return void Omitted parameters, explicit UTC/null and an all-true predicate produce byte-identical native components/times. */
	public function testDefaultOutputBytesAndOriginalObjectRemainUnchanged(): void {
		$calendar = $this->calendar('RRULE:FREQ=DAILY;COUNT=2');
		$original = $calendar->serialize();
		$from = new DateTimeImmutable('2026-01-01T00:00:00Z');
		$to = new DateTimeImmutable('2026-01-03T00:00:00Z');
		$expander = new EventExpander();
		$default = $expander->occurrences($calendar, $from, $to);
		self::assertCount(2, $default);
		self::assertSame($this->bytes($default), $this->bytes($expander->occurrences($calendar, $from, $to, new DateTimeZone('UTC'), null)));
		self::assertSame($this->bytes($default), $this->bytes($expander->occurrences($calendar, $from, $to, null, static fn (VEvent $event): bool => true)));
		self::assertSame('2026-01-01T00:00:00+00:00', $default[0]['start']->format('c'));
		self::assertSame('kept', (string)$default[0]['event']->{'X-UNKNOWN'});
		self::assertSame($original, $calendar->serialize());
	}

	/** @return void Native timezone is explicit for floating times; omitted timezone keeps the existing UTC default. */
	public function testFloatingValuesUseTheSuppliedNativeTimezoneOnly(): void {
		$calendar = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:floating\r\nDTSTART:20260101T100000\r\nDTEND:20260101T110000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$from = new DateTimeImmutable('2026-01-01T12:00:00Z');
		$to = new DateTimeImmutable('2026-01-01T16:00:00Z');
		$expander = new EventExpander();
		self::assertSame([], $expander->occurrences($calendar, $from, $to));
		$items = $expander->occurrences($calendar, $from, $to, new DateTimeZone('America/Sao_Paulo'));
		self::assertCount(1, $items);
		self::assertSame('2026-01-01T13:00:00+00:00', $items[0]['start']->setTimezone(new DateTimeZone('UTC'))->format('c'));
	}

	/** @return void A predicate failure propagates and restores Sabre globals; it never becomes an empty/permissive result. */
	public function testPredicateFailureAndWrongReturnTypeRestoreNativeSettings(): void {
		$old = Settings::$maxRecurrences;
		Settings::$maxRecurrences = 17;
		try {
			foreach ([static function (): bool { throw new RuntimeException('Predicate unavailable'); }, static fn () => null] as $predicate) {
				try {
					(new EventExpander())->occurrences($this->calendar('RRULE:FREQ=DAILY;COUNT=2'), new DateTimeImmutable('2026-01-01T00:00:00Z'),
						new DateTimeImmutable('2026-01-03T00:00:00Z'), null, $predicate);
					self::fail('Predicate failure became a result');
				} catch (RuntimeException|UnexpectedValueException $error) {
					self::assertContains($error->getMessage(), ['Predicate unavailable', 'Invalid occurrence predicate']);
					self::assertSame(17, Settings::$maxRecurrences);
				}
			}
		} finally { Settings::$maxRecurrences = $old; }
	}

	/** @param string $recurrence Native rule of the fixture. @return VCalendar Original source with an unknown property to preserve. */
	private function calendar(string $recurrence): VCalendar {
		return Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:series\r\nDTSTART:20260101T000000Z\r\nDTEND:20260101T001000Z\r\n$recurrence\r\nX-UNKNOWN:kept\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
	}

	/** @param array $items Native occurrences. @return string Exact component bytes and immutable times, with no object IDs. */
	private function bytes(array $items): string {
		return json_encode(array_map(static fn (array $item): array => [$item['event']->serialize(), $item['start']->format('c'), $item['end']->format('c')], $items), JSON_THROW_ON_ERROR);
	}
}
