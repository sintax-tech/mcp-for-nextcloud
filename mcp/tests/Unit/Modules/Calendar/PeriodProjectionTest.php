<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Modules\Calendar\Composing\SeriesSample;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\EventExpander;
use OCA\Mcp\Modules\Calendar\Presentation\{CalendarMessages, RecurrenceMessages};
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;

/** Stored PERIODs reach sampling and native listing with their own durations; only a projection may change. */
final class PeriodProjectionTest extends TestCase {
	/** @return void Both readers retain a period's two hours instead of the master's one, without changing stored bytes. */
	public function testPeriodDurationIsExactAndSourceBytesStayIntact(): void {
		$calendar = $this->calendar(); $before = $calendar->serialize();
		$rows = $this->rows($calendar);
		$period = array_values(array_filter($rows, static fn (array $row): bool => $row['start']->format('Ymd') === '20260401'));
		self::assertCount(1, $period);
		self::assertSame('2026-04-01T11:00:00+00:00', $period[0]['end']->format(DATE_ATOM));
		$events = (new SeriesSample())->firstEvents($calendar, 'period')['events'];
		$sample = array_values(array_filter($events, static fn ($event): bool => $event->DTSTART->getDateTime()->format('Ymd') === '20260401'));
		self::assertCount(1, $sample);
		self::assertSame('20260401T110000Z', (string)$sample[0]->DTEND);
		self::assertSame($before, $calendar->serialize());
	}

	/** @return void An original moved override wins, and a cancelled override cannot be replaced by a synthetic period. */
	public function testOriginalOverridesAndCancellationWin(): void {
		$calendar = $this->calendar('', "BEGIN:VEVENT\nUID:period\nRECURRENCE-ID:20260401T090000Z\nDTSTART:20260403T100000Z\nDTEND:20260403T120000Z\nEND:VEVENT\n"
			. "BEGIN:VEVENT\nUID:period\nRECURRENCE-ID:20260402T090000Z\nDTSTART:20260402T090000Z\nDTEND:20260402T100000Z\nSTATUS:CANCELLED\nEND:VEVENT");
		$rows = $this->rows($calendar);
		self::assertSame(['20260316', '20260403'], array_map(static fn (array $row): string => $row['start']->format('Ymd'), $rows));
		self::assertSame('2026-04-03T12:00:00+00:00', $rows[1]['end']->format(DATE_ATOM));
	}

	/** @return void An excluded PERIOD is never resurrected as a generated override. */
	public function testExdatesRemainExcluded(): void {
		$rows = $this->rows($this->calendar("EXDATE:20260401T090000Z,20260402T090000Z\n"));
		self::assertSame(['20260316'], array_map(static fn (array $row): string => $row['start']->format('Ymd'), $rows));
	}

	/** @return void Conflicting ends of one identity fail generically in both readers, with no raw parser exception chain. */
	public function testUnrepresentablePeriodIsGenericAndHasNoPrevious(): void {
		$calendar = $this->calendar("RDATE;VALUE=PERIOD:20260401T090000Z/PT3H\n");
		foreach ([fn () => $this->rows($calendar), fn () => (new SeriesSample())->firstEvents($calendar, 'period')] as $read) {
			try { $read(); self::fail('Conflicting PERIODs were admitted'); }
			catch (CalendarException $error) {
				self::assertSame(CalendarMessages::conflict(RecurrenceMessages::unreadableRepetition()), $error->getMessage());
				self::assertNull($error->getPrevious());
			}
		}
	}

	/** @param string $properties Extra master properties. @param string $overrides Original components. @return VCalendar Imported native object. */
	private function calendar(string $properties = '', string $overrides = ''): VCalendar {
		return SeriesSplitCalendars::read(SeriesSplitCalendars::calendar("UID:period\nDTSTAMP:20260301T000000Z\nDTSTART:20260316T090000Z\nDTEND:20260316T100000Z\nRDATE;VALUE=PERIOD:20260401T090000Z/PT2H,20260402T090000Z/PT2H\n" . $properties, $overrides));
	}

	/** @param VCalendar $calendar Unmodified stored object. @return list<array<string,mixed>> Native listing projection. */
	private function rows(VCalendar $calendar): array {
		return (new EventExpander())->occurrences($calendar, new DateTimeImmutable('2026-03-01Z'), new DateTimeImmutable('2026-05-01Z'));
	}
}
