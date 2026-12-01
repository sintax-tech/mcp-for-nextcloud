<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Composing\{EventBuilder, ExplicitDates, NominalSet, RuleTruncation, SeriesPartition, SplitSeries};
use OCA\Mcp\Modules\Calendar\Locating\OccurrenceId;
use PHPUnit\Framework\TestCase;

/** One series becomes two by the original identity of the cut, with every future identity kept exactly. */
final class SeriesPartitionTest extends TestCase {
	/** @return void English source texts. */
	protected function setUp(): void { Translator::reset(); }

	/** @return void DST, a moved override on each side of the cut, alarms, unknown fields and calendar-level data. */
	public function testTimedSeriesAcrossDstKeepsExactIdentities(): void {
		$split = $this->split(SeriesSplitCalendars::weekly(), SeriesSplitCalendars::CUT);
		$old = SeriesSplitCalendars::read($split->old->serialize());
		$new = SeriesSplitCalendars::read($split->new->serialize());
		$oldMaster = SeriesSplitCalendars::master($old);
		$newMaster = SeriesSplitCalendars::master($new);

		self::assertSame(['FREQ' => 'WEEKLY', 'UNTIL' => '20260330T065959Z'], SeriesSplitCalendars::rule($oldMaster));
		self::assertSame([], SeriesSplitCalendars::values($oldMaster, 'EXDATE'));
		self::assertSame(['2026-03-23T08:00:00Z'], SeriesSplitCalendars::overrides($old), 'An override is partitioned by RECURRENCE-ID, not by its moved start');
		self::assertSame('split', (string)$oldMaster->UID);
		self::assertSame('4', (string)$oldMaster->SEQUENCE);
		self::assertSame('fork-uid', (string)$oldMaster->{'RELATED-TO'});
		self::assertSame('SIBLING', (string)$oldMaster->{'RELATED-TO'}['RELTYPE']);

		self::assertSame('fork-uid', (string)$newMaster->UID);
		self::assertNull($newMaster->{'RECURRENCE-ID'});
		self::assertSame('20260330T090000', $newMaster->DTSTART->getValue());
		self::assertSame('Europe/Berlin', (string)$newMaster->DTSTART['TZID']);
		self::assertSame('20260330T100000', $newMaster->DTEND->getValue());
		self::assertSame(['COUNT' => '4', 'FREQ' => 'WEEKLY'], SeriesSplitCalendars::rule($newMaster), 'Remaining COUNT is the original minus the RRULE slots before the cut');
		self::assertSame(['TZID=Europe/Berlin:20260406T090000'], SeriesSplitCalendars::values($newMaster, 'EXDATE'));
		self::assertSame(['2026-04-13T07:00:00Z'], SeriesSplitCalendars::overrides($new));
		self::assertSame('0', (string)$newMaster->SEQUENCE);
		self::assertSame('split', (string)$newMaster->{'RELATED-TO'});
		self::assertSame('SIBLING', (string)$newMaster->{'RELATED-TO'}['RELTYPE']);
		self::assertSame('master-extension', (string)$newMaster->{'X-CLIENT'});
		self::assertSame('Reminder', (string)$newMaster->VALARM->DESCRIPTION);
		foreach ($new->select('VEVENT') as $event) { self::assertSame('fork-uid', (string)$event->UID); }
		foreach ([$old, $new] as $calendar) {
			self::assertSame('Imported', (string)$calendar->{'X-WR-CALNAME'});
			self::assertCount(1, $calendar->select('VTIMEZONE'));
		}
		$migrated = null;
		foreach ($new->select('VEVENT') as $event) { if (isset($event->{'RECURRENCE-ID'})) { $migrated = $event; } }
		self::assertSame('future-extension', (string)$migrated->{'X-CLIENT'});
		self::assertSame('9', (string)$migrated->SEQUENCE);
		self::assertSame('20260329T100000Z', $migrated->DTSTART->getValue(), 'A migrated override keeps its own moved start');
		self::assertSame([1, 0, 1], [$split->exceptions, $split->additionalDates, $split->exceptDates]);
	}

	/** @return void DATE series cut by civil days, with an exclusive DTEND day. */
	public function testAllDaySeriesUsesCivilDays(): void {
		$split = $this->split(SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260301T000000Z\nDTSTART;VALUE=DATE:20260301\n"
			. "DTEND;VALUE=DATE:20260302\nRRULE:FREQ=DAILY;COUNT=10\nSUMMARY:Days"), '2026-03-04');
		$old = SeriesSplitCalendars::master($split->old);
		$new = SeriesSplitCalendars::master($split->new);
		self::assertSame(['FREQ' => 'DAILY', 'UNTIL' => '20260303'], SeriesSplitCalendars::rule($old));
		self::assertSame('20260304', $new->DTSTART->getValue());
		self::assertFalse($new->DTSTART->hasTime());
		self::assertSame('20260305', $new->DTEND->getValue());
		self::assertSame(['COUNT' => '7', 'FREQ' => 'DAILY'], SeriesSplitCalendars::rule($new));
	}

	/** @return void UNTIL stays an inclusive limit on the new series; the old one ends strictly before the cut. */
	public function testUntilStaysInclusiveOnTheNewSeries(): void {
		$split = $this->split(SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260101T000000Z\nDTSTART:20260105T100000Z\nDTEND:20260105T110000Z\n"
			. "RRULE:FREQ=MONTHLY;BYDAY=1MO;UNTIL=20260601T100000Z\nSUMMARY:Monthly"), '2026-03-02T10:00:00Z');
		self::assertSame(['BYDAY' => '1MO', 'FREQ' => 'MONTHLY', 'UNTIL' => '20260302T095959Z'], SeriesSplitCalendars::rule(SeriesSplitCalendars::master($split->old)));
		$new = SeriesSplitCalendars::master($split->new);
		self::assertSame('20260302T100000Z', $new->DTSTART->getValue());
		self::assertSame('20260302T110000Z', $new->DTEND->getValue());
		self::assertSame(['BYDAY' => '1MO', 'FREQ' => 'MONTHLY', 'UNTIL' => '20260601T100000Z'], SeriesSplitCalendars::rule($new));
	}

	/** @return void EXDATE and RDATE never consume or restore COUNT; INTERVAL and multiple BYDAY keep their phase. */
	public function testCountIgnoresExcludedAndExplicitDates(): void {
		$split = $this->split(SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260101T000000Z\nDTSTART:20260105T090000Z\nDTEND:20260105T100000Z\n"
			. "RRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE,FR;COUNT=9\nEXDATE:20260107T090000Z\nRDATE:20260114T090000Z\nSUMMARY:Biweekly"), '2026-01-21T09:00:00Z');
		$old = SeriesSplitCalendars::master($split->old);
		$new = SeriesSplitCalendars::master($split->new);
		self::assertSame(['BYDAY' => 'MO,WE,FR', 'FREQ' => 'WEEKLY', 'INTERVAL' => '2', 'UNTIL' => '20260121T085959Z'], SeriesSplitCalendars::rule($old));
		self::assertSame([':20260107T090000Z'], SeriesSplitCalendars::values($old, 'EXDATE'));
		self::assertSame([':20260114T090000Z'], SeriesSplitCalendars::values($old, 'RDATE'));
		self::assertSame(['BYDAY' => 'MO,WE,FR', 'COUNT' => '5', 'FREQ' => 'WEEKLY', 'INTERVAL' => '2'], SeriesSplitCalendars::rule($new));
		self::assertSame([], SeriesSplitCalendars::values($new, 'EXDATE'));
		self::assertSame([], SeriesSplitCalendars::values($new, 'RDATE'));
		self::assertSame([0, 0, 0], [$split->exceptions, $split->additionalDates, $split->exceptDates]);
	}

	/** @return void Several RDATE/EXDATE properties are divided value by value, keeping TZID and PERIOD semantics. */
	public function testExplicitDatesSplitValueByValue(): void {
		$split = $this->split(SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260101T000000Z\n"
			. "DTSTART;TZID=America/Sao_Paulo:20260302T080000\nDTEND;TZID=America/Sao_Paulo:20260302T090000\nRRULE:FREQ=DAILY;COUNT=10\n"
			. "RDATE;TZID=America/Sao_Paulo:20260301T170000,20260305T170000\nRDATE;VALUE=PERIOD:20260304T120000Z/PT2H\n"
			. "EXDATE;TZID=America/Sao_Paulo:20260303T080000,20260306T080000\nSUMMARY:Daily"), '2026-03-04T11:00:00Z');
		$old = SeriesSplitCalendars::master($split->old);
		$new = SeriesSplitCalendars::master($split->new);
		self::assertSame(['TZID=America/Sao_Paulo:20260301T170000'], SeriesSplitCalendars::values($old, 'RDATE'));
		self::assertSame(['TZID=America/Sao_Paulo:20260303T080000'], SeriesSplitCalendars::values($old, 'EXDATE'));
		self::assertSame(['TZID=America/Sao_Paulo:20260305T170000', 'VALUE=PERIOD:20260304T120000Z/PT2H'], SeriesSplitCalendars::values($new, 'RDATE'));
		self::assertSame(['TZID=America/Sao_Paulo:20260306T080000'], SeriesSplitCalendars::values($new, 'EXDATE'));
		self::assertSame(['COUNT' => '8', 'FREQ' => 'DAILY'], SeriesSplitCalendars::rule($new));
		self::assertSame([0, 2, 1], [$split->exceptions, $split->additionalDates, $split->exceptDates]);
	}

	/** @return void An override at the cut moves once, with its own content, and is never dropped or duplicated. */
	public function testOverrideAtTheCutMovesOnce(): void {
		$split = $this->split(str_replace('END:VCALENDAR', "BEGIN:VEVENT\r\nUID:split\r\nDTSTAMP:20260302T000000Z\r\n"
			. "RECURRENCE-ID;TZID=Europe/Berlin:20260330T090000\r\nDTSTART;TZID=Europe/Berlin:20260330T113000\r\n"
			. "DTEND;TZID=Europe/Berlin:20260330T123000\r\nSUMMARY:At the cut\r\nEND:VEVENT\r\nEND:VCALENDAR", SeriesSplitCalendars::weekly()), SeriesSplitCalendars::CUT);
		self::assertSame(['2026-03-30T07:00:00Z', '2026-04-13T07:00:00Z'], SeriesSplitCalendars::overrides($split->new));
		self::assertSame(['2026-03-23T08:00:00Z'], SeriesSplitCalendars::overrides($split->old));
		$found = [];
		foreach ($split->new->select('VEVENT') as $event) { $found[] = (string)$event->SUMMARY; }
		self::assertContains('At the cut', $found);
		self::assertSame(2, $split->exceptions);
	}

	/** @return void A future cancelled override keeps its status in the new series. */
	public function testCancelledFutureOverrideMigrates(): void {
		$split = $this->split(str_replace('END:VCALENDAR', "BEGIN:VEVENT\r\nUID:split\r\nDTSTAMP:20260302T000000Z\r\n"
			. "RECURRENCE-ID;TZID=Europe/Berlin:20260420T090000\r\nDTSTART;TZID=Europe/Berlin:20260420T090000\r\n"
			. "DTEND;TZID=Europe/Berlin:20260420T100000\r\nSTATUS:CANCELLED\r\nEND:VEVENT\r\nEND:VCALENDAR", SeriesSplitCalendars::weekly()), SeriesSplitCalendars::CUT);
		$statuses = [];
		foreach ($split->new->select('VEVENT') as $event) { $statuses[] = (string)$event->STATUS; }
		self::assertContains('CANCELLED', $statuses);
		self::assertSame(['2026-04-13T07:00:00Z', '2026-04-20T07:00:00Z'], SeriesSplitCalendars::overrides($split->new));
	}

	/** @return void An override still takes precedence over the EXDATE of its identity, as in Sabre: that live occurrence is a cut. */
	public function testExcludedIdentityWithLiveOverrideIsACut(): void {
		$split = $this->split(str_replace('END:VCALENDAR', "BEGIN:VEVENT\r\nUID:split\r\nDTSTAMP:20260302T000000Z\r\n"
			. "RECURRENCE-ID;TZID=Europe/Berlin:20260406T090000\r\nDTSTART;TZID=Europe/Berlin:20260406T140000\r\n"
			. "DTEND;TZID=Europe/Berlin:20260406T150000\r\nSUMMARY:Live despite EXDATE\r\nEND:VEVENT\r\nEND:VCALENDAR", SeriesSplitCalendars::weekly()), '2026-04-06T07:00:00Z');
		$new = SeriesSplitCalendars::master($split->new);
		self::assertSame('20260406T090000', $new->DTSTART->getValue());
		self::assertSame(['2026-04-06T07:00:00Z', '2026-04-13T07:00:00Z'], SeriesSplitCalendars::overrides($split->new));
		self::assertSame(['2026-03-23T08:00:00Z'], SeriesSplitCalendars::overrides($split->old));
	}

	/** @return void Cutting on an explicit date that coincides with a rule slot is allowed and never doubles the new start. */
	public function testExplicitDateOnARuleSlotIsAllowed(): void {
		$split = $this->split(str_replace('SUMMARY:Weekly', "RDATE;TZID=Europe/Berlin:20260330T090000\r\nSUMMARY:Weekly", SeriesSplitCalendars::weekly()), SeriesSplitCalendars::CUT);
		self::assertSame([], SeriesSplitCalendars::values(SeriesSplitCalendars::master($split->new), 'RDATE'));
		self::assertSame([], SeriesSplitCalendars::values(SeriesSplitCalendars::master($split->old), 'RDATE'));
		self::assertSame(0, $split->additionalDates);
	}

	/** @return void A series made only of explicit dates is cut at one of them. */
	public function testExplicitOnlySeriesSplitsAtAnExplicitDate(): void {
		$split = $this->split(SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260101T000000Z\nDTSTART:20260302T090000Z\nDTEND:20260302T100000Z\n"
			. "RDATE:20260305T090000Z,20260310T090000Z,20260320T090000Z\nSUMMARY:Dates"), '2026-03-10T09:00:00Z');
		$old = SeriesSplitCalendars::master($split->old);
		$new = SeriesSplitCalendars::master($split->new);
		self::assertNull($old->RRULE);
		self::assertSame([':20260305T090000Z'], SeriesSplitCalendars::values($old, 'RDATE'));
		self::assertSame('20260310T090000Z', $new->DTSTART->getValue());
		self::assertSame([':20260320T090000Z'], SeriesSplitCalendars::values($new, 'RDATE'));
		self::assertSame(1, $split->additionalDates);
	}

	/** @return void A floating series keeps a floating UNTIL. */
	public function testFloatingSeriesKeepsFloatingUntil(): void {
		$split = $this->split(SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260101T000000Z\nDTSTART:20260302T090000\nDTEND:20260302T100000\n"
			. "RRULE:FREQ=DAILY;COUNT=5\nSUMMARY:Floating"), '2026-03-04T09:00:00Z');
		self::assertSame(['FREQ' => 'DAILY', 'UNTIL' => '20260304T085959'], SeriesSplitCalendars::rule(SeriesSplitCalendars::master($split->old)));
		$new = SeriesSplitCalendars::master($split->new);
		self::assertSame('20260304T090000', $new->DTSTART->getValue());
		self::assertSame(['COUNT' => '3', 'FREQ' => 'DAILY'], SeriesSplitCalendars::rule($new));
	}

	/** @param string $ics Stored object. @param string $cut Original identity. @return SplitSeries Partition with a fixed new UID. */
	private function split(string $ics, string $cut): SplitSeries {
		$calendar = SeriesSplitCalendars::read($ics);
		$id = OccurrenceId::parse($cut, SeriesSplitCalendars::master($calendar), $calendar, 'splitFrom');
		$split = self::partition()->split($calendar, $id, 'fork-uid', new DateTimeImmutable('2026-03-10T12:00:00Z'));
		self::assertSame(SeriesSplitCalendars::read($ics)->serialize(), $calendar->serialize(), 'The partition works on clones; the stored object never changes');
		return $split;
	}

	/** @return SeriesPartition Production partition over native Sabre iteration. */
	public static function partition(): SeriesPartition {
		return new SeriesPartition(new NominalSet(), new ExplicitDates(), new RuleTruncation(), new EventBuilder());
	}
}
