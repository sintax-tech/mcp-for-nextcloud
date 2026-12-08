<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Mcp\Modules\Calendar\Locating\EventExpander;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\{Reader, Settings};

/** Native source pagination stops at its one-item proof without materializing earlier or later pages. */
final class EventExpanderPageTest extends TestCase {
	/** @return void Offsets beyond the old list cap work, with only one page plus one proof observed after skipping. */
	public function testNativePageStopsAtOffsetPlusLimitPlusOne(): void {
		$seen = 0;
		$result = (new EventExpander())->page($this->calendar(1000), new DateTimeImmutable('2026-01-01T00:00:00Z'),
			new DateTimeImmutable('2026-03-01T00:00:00Z'), 500, 20, null, static function (VEvent $event) use (&$seen): bool { $seen++; return true; });
		self::assertSame(521, $seen);
		self::assertCount(20, $result['items']);
		self::assertTrue($result['hasMore']);
		self::assertSame('2026-01-21T20:00:00+00:00', $result['items'][0]['start']->format('c'));
	}

	/** @return void Concatenated bounded native pages equal the existing small-list output byte for byte. */
	public function testPagesPreserveDefaultNativeBytesAndExactEnd(): void {
		$calendar = $this->calendar(5);
		$original = $calendar->serialize();
		$expander = new EventExpander();
		$from = new DateTimeImmutable('2026-01-01T00:00:00Z');
		$to = new DateTimeImmutable('2026-01-02T00:00:00Z');
		$one = $expander->page($calendar, $from, $to, 0, 2);
		$two = $expander->page($calendar, $from, $to, 2, 2);
		$three = $expander->page($calendar, $from, $to, 4, 2);
		self::assertTrue($one['hasMore']);
		self::assertTrue($two['hasMore']);
		self::assertFalse($three['hasMore']);
		self::assertCount(1, $three['items']);
		$bytes = static fn (array $items): string => json_encode(array_map(static fn (array $item): array => [$item['event']->serialize(), $item['start']->format('c'), $item['end']->format('c')], $items), JSON_THROW_ON_ERROR);
		self::assertSame($bytes($expander->occurrences($calendar, $from, $to)), $bytes([...$one['items'], ...$two['items'], ...$three['items']]));
		self::assertSame($original, $calendar->serialize());
	}

	/** @return void Early stop restores Sabre globals; an optional identity predicate does not consume offset or result slots. */
	public function testPredicateAndEarlyStopRetainNativeSettings(): void {
		$old = Settings::$maxRecurrences;
		Settings::$maxRecurrences = 7;
		try {
			$seen = 0;
			$result = (new EventExpander())->page($this->calendar(20), new DateTimeImmutable('2026-01-01T00:00:00Z'),
				new DateTimeImmutable('2026-01-02T00:00:00Z'), 0, 1, new DateTimeZone('UTC'), static function (VEvent $event) use (&$seen): bool { return ++$seen > 5; });
			self::assertSame(7, $seen);
			self::assertCount(1, $result['items']);
			self::assertTrue($result['hasMore']);
			self::assertSame(7, Settings::$maxRecurrences);
		} finally { Settings::$maxRecurrences = $old; }
	}

	/** @return void Invalid source pagination is refused before native iteration and never clipped. */
	public function testInvalidNativePageBoundsAreRefused(): void {
		foreach ([[-1, 1], [500000, 1], [0, 0], [0, 51]] as [$offset, $limit]) {
			try { (new EventExpander())->page($this->calendar(2), new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'), $offset, $limit); self::fail('Invalid page accepted'); }
			catch (InvalidArgumentException $error) { self::assertSame('Invalid occurrence page', $error->getMessage()); }
		}
	}

	/** @param int $count Native hourly source count. @return VCalendar Original source to expand through Sabre. */
	private function calendar(int $count): VCalendar {
		return Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:series\r\nDTSTART:20260101T000000Z\r\nDTEND:20260101T001000Z\r\nRRULE:FREQ=HOURLY;COUNT=$count\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
	}
}
