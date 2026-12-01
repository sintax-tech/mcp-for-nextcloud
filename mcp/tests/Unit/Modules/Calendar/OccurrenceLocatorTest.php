<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\OccurrenceLocator;
use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** Original recurrence identity is independent of a moved DTSTART and of the order of VEVENTs in an import. */
final class OccurrenceLocatorTest extends TestCase {
	/** @return iterable<string, array{string, string, string, string}> DTSTART/DTEND parameters, first value, selector and canonical RID. */
	public static function forms(): iterable {
		yield 'DATE' => [';VALUE=DATE', '20260316', '2026-03-23', 'RECURRENCE-ID;VALUE=DATE:20260323'];
		yield 'UTC' => ['', '20260316T090000Z', '2026-03-23T09:00:00Z', 'RECURRENCE-ID:20260323T090000Z'];
		yield 'IANA and equivalent offset' => [';TZID=Europe/Berlin', '20260316T090000', '2026-03-30T10:00:00+03:00', 'RECURRENCE-ID;TZID=Europe/Berlin:20260330T090000'];
		yield 'Windows alias' => [';TZID=W. Europe Standard Time', '20260316T090000', '2026-03-30T07:00:00Z', 'RECURRENCE-ID;TZID=W. Europe Standard Time:20260330T090000'];
		yield 'floating' => ['', '20260316T090000', '2026-03-23T09:00:00Z', 'RECURRENCE-ID:20260323T090000'];
	}

	/**
	 * @param string $parameters Original DTSTART type and zone parameters.
	 * @param string $value First occurrence in the imported representation.
	 * @param string $selector Original occurrence as a civil day or explicit instant.
	 * @param string $rid Expected RECURRENCE-ID line.
	 * @return void Sabre supplies the occurrence; its identity keeps the master's type/TZID, including floating values.
	 */
	#[DataProvider('forms')]
	public function testFindsNativeOccurrenceWithOriginalTypeAndZone(string $parameters, string $value, string $selector, string $rid): void {
		$stored = self::stored("BEGIN:VEVENT\nUID:s1\nDTSTAMP:20260301T000000Z\nDTSTART$parameters:$value\nDURATION:PT1H\n"
			. "SUMMARY:Master\nRRULE:FREQ=WEEKLY;COUNT=4\nX-CLIENT:kept\nEND:VEVENT");
		$before = $stored->vcalendar->serialize();
		$found = (new OccurrenceLocator())->find($stored, $selector);
		self::assertFalse($found->existing);
		self::assertSame('s1', (string)$found->event->UID);
		self::assertSame('kept', (string)$found->event->{'X-CLIENT'});
		self::assertSame($rid . "\r\n", $found->id->property()->serialize());
		self::assertSame($rid . "\r\n", $found->event->{'RECURRENCE-ID'}->serialize());
		self::assertFalse(isset($found->event->RRULE) || isset($found->event->RDATE) || isset($found->event->EXDATE));
		self::assertSame($before, $stored->vcalendar->serialize(), 'Locating must never mutate the stored object');
	}

	/** @return void An existing override with UTC-equivalent RID is selected by its old instant, even before the master. */
	public function testMovedOverrideIsMatchedByOriginalInstantAndUpdatedInPlace(): void {
		$stored = self::stored(self::override('20260323T080000Z', '20260325T110000Z') . "\n" . self::master());
		$found = (new OccurrenceLocator())->find($stored, '2026-03-23T09:00:00+01:00');
		self::assertTrue($found->existing);
		self::assertSame($stored->vcalendar->VEVENT, $found->event);
		self::assertSame('20260325T110000Z', $found->event->DTSTART->getValue());
		self::assertSame('RECURRENCE-ID;TZID=Europe/Berlin:20260323T090000' . "\r\n", $found->id->property()->serialize());
		$this->expectException(CalendarException::class);
		(new OccurrenceLocator())->find($stored, '2026-03-25T11:00:00Z');
	}

	/** @return void Two overrides denoting the same original instant are refused instead of picking or duplicating one. */
	public function testDuplicateIdentityIsRefused(): void {
		$stored = self::stored(self::master() . "\n" . self::override('20260323T080000Z', '20260325T110000Z')
			. "\n" . self::override('20260323T080000Z', '20260326T110000Z'));
		$this->expectException(CalendarException::class);
		(new OccurrenceLocator())->find($stored, '2026-03-23T08:00:00Z');
	}

	/** @return void A DATE override cannot masquerade as the timed instance and then survive next to a second override. */
	public function testWronglyTypedImportedOverrideIsRefusedBeforeDuplication(): void {
		$override = str_replace('RECURRENCE-ID:20260323T080000Z', 'RECURRENCE-ID;VALUE=DATE:20260323',
			self::override('20260323T080000Z', '20260325T110000Z'));
		$this->expectException(CalendarException::class);
		(new OccurrenceLocator())->find(self::stored(self::master() . "\n" . $override), '2026-03-23T08:00:00Z');
	}

	/** @return void RANGE=THISANDFUTURE cannot be mistaken for an isolated exception and silently change later occurrences. */
	public function testThisAndFutureOverrideIsRefusedForAnIsolatedEdit(): void {
		$override = str_replace('RECURRENCE-ID:', 'RECURRENCE-ID;RANGE=THISANDFUTURE:', self::override('20260323T080000Z', '20260325T110000Z'));
		$this->expectException(CalendarException::class);
		(new OccurrenceLocator())->find(self::stored(self::master() . "\n" . $override), '2026-03-23T08:00:00Z');
	}

	/** @return iterable<string, array{string, string, class-string<\Throwable>}> Refused series and selectors. */
	public static function missing(): iterable {
		yield 'excluded' => [str_replace('RRULE:', "EXDATE;TZID=Europe/Berlin:20260323T090000\nRRULE:", self::master()), '2026-03-23T08:00:00Z', CalendarException::class];
		yield 'not a start' => [self::master(), '2026-03-23T08:30:00Z', CalendarException::class];
		yield 'after COUNT' => [self::master(), '2026-04-13T07:00:00Z', CalendarException::class];
		yield 'DATE supplied for timed series' => [self::master(), '2026-03-23', CalendarArgumentException::class];
		yield 'fractional instant differs' => [self::master(), '2026-03-23T08:00:00.123Z', CalendarArgumentException::class];
		yield 'single event' => [str_replace("RRULE:FREQ=WEEKLY;COUNT=4\n", '', self::master()), '2026-03-16T08:00:00Z', CalendarException::class];
	}

	/**
	 * @param string $events Imported VEVENT blocks.
	 * @param string $selector Requested original identity.
	 * @param class-string<\Throwable> $exception Honest refusal type.
	 * @return void Invalid, excluded or absent identities never resolve to a fresh override.
	 */
	#[DataProvider('missing')]
	public function testMissingOrWronglyTypedOccurrenceIsRefused(string $events, string $selector, string $exception): void {
		$this->expectException($exception);
		(new OccurrenceLocator())->find(self::stored($events), $selector);
	}

	/** @return void A finite COUNT at Sabre's inclusive ceiling can still select its last occurrence. */
	public function testLastNativeCountOccurrenceCanBeSelected(): void {
		$stored = self::stored(str_replace(['FREQ=WEEKLY;COUNT=4', 'TZID=Europe/Berlin'], ['FREQ=DAILY;COUNT=3500', 'TZID=UTC'], self::master()));
		$last = (new \DateTimeImmutable('2026-03-16T09:00:00Z'))->modify('+3499 days')->format(DATE_ATOM);
		self::assertFalse((new OccurrenceLocator())->find($stored, $last)->existing);
	}

	/** @return string A weekly Berlin master with four occurrences crossing DST. */
	private static function master(): string {
		return "BEGIN:VEVENT\nUID:s1\nDTSTAMP:20260301T000000Z\nDTSTART;TZID=Europe/Berlin:20260316T090000\n"
			. "DTEND;TZID=Europe/Berlin:20260316T100000\nSUMMARY:Master\nRRULE:FREQ=WEEKLY;COUNT=4\nEND:VEVENT";
	}

	/** @param string $rid UTC original identity. @param string $start UTC moved start. @return string Imported override. */
	private static function override(string $rid, string $start): string {
		return "BEGIN:VEVENT\nUID:s1\nDTSTAMP:20260301T000000Z\nRECURRENCE-ID:$rid\nDTSTART:$start\n"
			. "DURATION:PT1H\nSUMMARY:Moved\nX-CLIENT:override\nEND:VEVENT";
	}

	/** @param string $events VEVENT blocks. @return StoredEvent Imported object with stable ETag. */
	private static function stored(string $events): StoredEvent {
		return new StoredEvent(1, 's1.ics', '"v1"', Reader::read(str_replace("\n", "\r\n",
			"BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//Occurrence proof//EN\n$events\nEND:VCALENDAR\n")));
	}
}
