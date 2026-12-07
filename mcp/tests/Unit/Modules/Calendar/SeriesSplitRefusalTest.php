<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Composing\{NominalSet, SplitIdentities};
use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use OCA\Mcp\Modules\Calendar\Locating\OccurrenceId;
use OCA\Mcp\Modules\Calendar\Presentation\SeriesSplitMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Cuts that would fabricate an empty series, cut outside the rule or move identities are refused before any write. */
final class SeriesSplitRefusalTest extends TestCase {
	/** @return void English source texts. */
	protected function setUp(): void { Translator::reset(); }

	/** @return iterable<string, array{string, string, string}> Stored object, original identity and the refusal it gets. */
	public static function refusals(): iterable {
		$weekly = SeriesSplitCalendars::weekly();
		yield 'first occurrence' => [$weekly, '2026-03-16T08:00:00Z', SeriesSplitMessages::firstOccurrence()];
		yield 'excluded first leaves no earlier occurrence' => [str_replace('EXDATE;TZID=Europe/Berlin:20260406T090000', 'EXDATE;TZID=Europe/Berlin:20260316T090000,20260406T090000', $weekly), '2026-03-23T08:00:00Z', SeriesSplitMessages::firstOccurrence()];
		yield 'instant between occurrences' => [$weekly, '2026-03-31T07:00:00Z', SeriesSplitMessages::notOccurrence()];
		yield 'excluded occurrence' => [$weekly, '2026-04-06T07:00:00Z', SeriesSplitMessages::notOccurrence()];
		yield 'after the end of the series' => [$weekly, '2026-04-27T07:00:00Z', SeriesSplitMessages::notOccurrence()];
		yield 'explicit date outside the rule phase' => [str_replace('SUMMARY:Weekly', "RDATE;TZID=Europe/Berlin:20260401T090000\r\nSUMMARY:Weekly", $weekly), '2026-04-01T07:00:00Z', SeriesSplitMessages::outOfPhase()];
		$periods = static fn (string $values): string => SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260101T000000Z\nDTSTART:20260316T090000Z\n"
			. "DTEND:20260316T100000Z\nRRULE:FREQ=WEEKLY;COUNT=6\nRDATE;VALUE=PERIOD:$values\nSUMMARY:Weekly");
		yield 'periods of one start with conflicting ends, matching one last' => [$periods('20260330T090000Z/PT2H,20260330T090000Z/PT1H'), '2026-03-30T09:00:00Z', \OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages::unreadableRepetition()];
		yield 'periods of one start with conflicting ends, matching one first' => [$periods('20260330T090000Z/PT1H,20260330T090000Z/PT2H'), '2026-03-30T09:00:00Z', \OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages::unreadableRepetition()];
		yield 'period at the cut lasting longer than the master' => [SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260101T000000Z\nDTSTART:20260316T090000Z\n"
			. "DTEND:20260316T100000Z\nRRULE:FREQ=WEEKLY;COUNT=6\nRDATE;VALUE=PERIOD:20260330T090000Z/PT2H\nSUMMARY:Weekly"), '2026-03-30T09:00:00Z', \OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages::unreadableRepetition()];
		$single = SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260101T000000Z\nDTSTART:20260302T090000Z\nDTEND:20260302T100000Z\nSUMMARY:Once");
		yield 'single occurrence at its start' => [$single, '2026-03-02T09:00:00Z', SeriesSplitMessages::firstOccurrence()];
		yield 'single occurrence elsewhere' => [$single, '2026-03-03T09:00:00Z', SeriesSplitMessages::notOccurrence()];
		yield 'after the last slot of a COUNT' => [SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260101T000000Z\nDTSTART:20260302T090000Z\nDTEND:20260302T100000Z\nRRULE:FREQ=DAILY;COUNT=5\nSUMMARY:Daily"), '2026-03-07T09:00:00Z', SeriesSplitMessages::notOccurrence()];
		$cancelled = static fn (string $rid): string => str_replace('END:VCALENDAR', "BEGIN:VEVENT\r\nUID:split\r\nDTSTAMP:20260302T000000Z\r\n"
			. "RECURRENCE-ID;TZID=Europe/Berlin:$rid\r\nDTSTART;TZID=Europe/Berlin:$rid\r\nSTATUS:CANCELLED\r\nEND:VEVENT\r\nEND:VCALENDAR", $weekly);
		yield 'only earlier occurrence is cancelled' => [$cancelled('20260316T090000'), '2026-03-23T08:00:00Z', SeriesSplitMessages::firstOccurrence()];
		yield 'cancelled occurrence at the cut' => [$cancelled('20260330T090000'), SeriesSplitCalendars::CUT, SeriesSplitMessages::notOccurrence()];
	}

	/** @param string $ics Stored object. @param string $cut Original identity. @param string $message Exact guidance. @return void Nothing is projected for a refused cut. */
	#[DataProvider('refusals')]
	public function testRefusedCut(string $ics, string $cut, string $message): void {
		$calendar = SeriesSplitCalendars::read($ics);
		$id = OccurrenceId::parse($cut, SeriesSplitCalendars::master($calendar), $calendar, 'splitFrom');
		$this->expectException(CalendarException::class);
		$this->expectExceptionMessage($message);
		SeriesPartitionTest::partition()->split($calendar, $id, 'fork-uid', new DateTimeImmutable('2026-03-10T12:00:00Z'));
	}

	/** @return void A selector of the wrong value type names splitFrom, not recurrenceId. */
	public function testWrongValueTypeNamesTheSplitSelector(): void {
		$calendar = SeriesSplitCalendars::read(SeriesSplitCalendars::weekly());
		try {
			OccurrenceId::parse('2026-03-30', SeriesSplitCalendars::master($calendar), $calendar, 'splitFrom');
			self::fail('A DATE cannot identify a timed occurrence');
		} catch (CalendarArgumentException $error) {
			self::assertStringContainsString('splitFrom', $error->getMessage());
			self::assertStringNotContainsString('recurrenceId', $error->getMessage());
		}
	}

	/** @return void When daylight saving time ends, two instants share one Berlin local time; only the instant that time reads back as is a cut. */
	public function testAmbiguousLocalTimeKeepsOnlyTheInstantItReadsBack(): void {
		$ics = SeriesSplitCalendars::calendar("UID:fold\nDTSTAMP:20261001T000000Z\nDTSTART;TZID=Europe/Berlin:20261020T023000\n"
			. "DTEND;TZID=Europe/Berlin:20261020T033000\nRRULE:FREQ=DAILY;COUNT=10\nSUMMARY:Fold");
		$master = SeriesSplitCalendars::master(SeriesSplitCalendars::read($ics));
		$native = new \Sabre\VObject\Recur\RRuleIterator($master->RRULE->getParts(), $master->DTSTART->getDateTime(new DateTimeZone('UTC')));
		$slots = [];
		while ($native->valid()) { $slots[] = $native->current()->getTimestamp(); $native->next(); }
		self::assertCount(10, $slots, 'The independent native RRULE walk must be complete');
		$accepted = []; $roundTrips = [];
		foreach (['2026-10-25T00:30:00Z', '2026-10-25T01:30:00Z'] as $instant) {
			$calendar = SeriesSplitCalendars::read($ics);
			$expected = (new DateTimeImmutable($instant))->getTimestamp();
			try {
				$id = OccurrenceId::parse($instant, SeriesSplitCalendars::master($calendar), $calendar, 'splitFrom');
			} catch (CalendarArgumentException $error) {
				self::assertStringContainsString('splitFrom', $error->getMessage());
				continue;
			}
			$roundTrips[] = $expected;
			if (!in_array($expected, $slots, true)) {
				try {
					SeriesPartitionTest::partition()->split($calendar, $id, 'fork-uid', new DateTimeImmutable('2026-10-01T12:00:00Z'));
					self::fail('A round-tripping RID outside the native rule must be refused');
				} catch (CalendarException $error) { self::assertSame(SeriesSplitMessages::notOccurrence(), $error->getMessage()); }
				self::assertSame($ics, $calendar->serialize(), 'Refusal never changes the source');
				continue;
			}
			$accepted[] = $expected;
			self::assertSame($expected, $id->property()->getDateTime(new DateTimeZone('UTC'))->getTimestamp(), 'The RECURRENCE-ID reads back as the requested instant');
			$split = SeriesPartitionTest::partition()->split($calendar, $id, 'fork-uid', new DateTimeImmutable('2026-10-01T12:00:00Z'));
			$new = SeriesSplitCalendars::master(SeriesSplitCalendars::read($split->new->serialize()));
			self::assertSame($expected, $new->DTSTART->getDateTime(new DateTimeZone('UTC'))->getTimestamp(), 'The new series starts at the requested instant');
			self::assertSame(gmdate('Ymd\THis\Z', $expected - 1), SeriesSplitCalendars::rule(SeriesSplitCalendars::master($split->old))['UNTIL']);
		}
		self::assertCount(1, $roundTrips, 'Two different instants never become one original identity');
		self::assertSame(array_values(array_intersect($roundTrips, $slots)), $accepted, 'Admit exactly the native rule and round-trip intersection');
	}

	/** @return iterable<string, array{string, int}> New-series proposals and how many migrated identities they lose. */
	public static function proposals(): iterable {
		$base = "UID:fork\nDTSTAMP:20260101T000000Z\nDTSTART:20260330T070000Z\nDTEND:20260330T080000Z\nSUMMARY:New\n";
		$override = static fn (string $rid): string => "BEGIN:VEVENT\nUID:fork\nDTSTAMP:20260101T000000Z\nRECURRENCE-ID:$rid\nDTSTART:20260402T100000Z\nDTEND:20260402T110000Z\nEND:VEVENT";
		yield 'unchanged pattern' => [SeriesSplitCalendars::calendar($base . "RRULE:FREQ=WEEKLY;COUNT=4\nEXDATE:20260406T070000Z", $override('20260413T070000Z')), 0];
		yield 'moved time loses the override and the exclusion' => [SeriesSplitCalendars::calendar(strtr($base, ['T070000Z' => 'T080000Z', 'T080000Z' => 'T090000Z']) . "RRULE:FREQ=WEEKLY;COUNT=4\nEXDATE:20260406T070000Z", $override('20260413T070000Z')), 2];
		yield 'new end before an override' => [SeriesSplitCalendars::calendar($base . "RRULE:FREQ=WEEKLY;COUNT=2\nEXDATE:20260406T070000Z", $override('20260413T070000Z')), 1];
		yield 'duplicate original identity' => [SeriesSplitCalendars::calendar($base . 'RRULE:FREQ=WEEKLY;COUNT=4', $override('20260413T070000Z') . "\n" . $override('20260413T070000Z')), 1];
		yield 'explicit date keeps its override' => [SeriesSplitCalendars::calendar($base . "RRULE:FREQ=WEEKLY;COUNT=2\nRDATE:20260415T070000Z", $override('20260415T070000Z')), 0];
	}

	/** @return void A migrated PERIOD replaced by a plain date of the same start loses its own end: counted as lost. */
	public function testPeriodReplacedByAPlainDateIsLost(): void {
		$series = static fn (string $rdate): \Sabre\VObject\Component\VCalendar => SeriesSplitCalendars::read(SeriesSplitCalendars::calendar(
			"UID:fork\nDTSTAMP:20260101T000000Z\nDTSTART:20260330T090000Z\nDTEND:20260330T100000Z\nRRULE:FREQ=WEEKLY;COUNT=4\n$rdate\nSUMMARY:New"));
		$identities = new SplitIdentities(new NominalSet());
		self::assertSame(1, $identities->lost($series('RDATE;VALUE=PERIOD:20260401T090000Z/PT2H'), $series('RDATE:20260401T090000Z'), 'fork'));
		self::assertSame(0, $identities->lost($series('RDATE;VALUE=PERIOD:20260401T090000Z/PT1H'), $series('RDATE:20260401T090000Z'), 'fork'), 'Same start and end is the same occurrence');
		self::assertSame(0, $identities->lost($series('RDATE;VALUE=PERIOD:20260401T090000Z/PT2H'), $series('RDATE;VALUE=PERIOD:20260401T090000Z/PT2H'), 'fork'));
	}

	/** @param string $ics Proposed new series. @param int $affected Exceptions that would lose their exact identity. @return void Counted without remapping or approximation. */
	#[DataProvider('proposals')]
	public function testAffectedIdentitiesAreCountedExactly(string $ics, int $affected): void {
		self::assertSame($affected, (new SplitIdentities(new NominalSet()))->affected(SeriesSplitCalendars::read($ics), 'fork'));
	}
}
