<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\ITip\Broker;
use Sabre\VObject\ITip\Message;
use Sabre\VObject\Reader;

/**
 * The iTIP messages the CalDAV Schedule plugin of server 34.0.4 and 35.0.1 derives from each recurrence write the
 * contract allows. The plugin hands every PUT to its own OCA\DAV\CalDAV\TipBroker, so these cases run the verbatim
 * broker of both pins; the MCP builds no iTIP message itself.
 */
final class RecurrenceSchedulingTest extends TestCase {
	/** Organizer address used by every case. */
	private const ORGANIZER = 'mailto:owner@example.org';
	/** Invited attendee address used by every case. */
	private const GUEST = 'mailto:guest@example.org';

	/** @return iterable<string, array{string}> both server pins */
	public static function pins(): iterable {
		yield 'NC34' => ['34'];
		yield 'NC35' => ['35'];
	}

	/**
	 * @param string $major server major version
	 * @return void cancelling with EXDATE on the master, as Calendar 6.6.2 does, sends one REQUEST of the series
	 *              carrying the EXDATE, never a CANCEL
	 */
	#[DataProvider('pins')]
	public function testExdateSendsTheSeriesWithTheExclusion(string $major): void {
		$messages = $this->schedule($major, [$this->master(2, ['EXDATE;TZID=America/Sao_Paulo:20261209T090000'])], [$this->master(1)]);
		self::assertSame([['REQUEST', self::GUEST, 's1', ['master|FREQ=WEEKLY;COUNT=4|20261209T090000|']]], $messages);
	}

	/**
	 * @param string $major server major version
	 * @return void a new STATUS:CANCELLED override that keeps the attendees sends a CANCEL of that instance only,
	 *              and the series REQUEST no longer carries it
	 */
	#[DataProvider('pins')]
	public function testCancelledOverrideWithAttendeesCancelsOneInstance(string $major): void {
		$messages = $this->schedule($major, [$this->master(2), $this->override(2, 'T090000', true, ['STATUS:CANCELLED'])], [$this->master(1)]);
		self::assertSame([
			['CANCEL', self::GUEST, 's1', ['20261209T090000|||CANCELLED']],
			['REQUEST', self::GUEST, 's1', ['master|FREQ=WEEKLY;COUNT=4||']],
		], $messages);
	}

	/**
	 * @param string $major server major version
	 * @return void without attendees the cancelled override is invisible to the broker: the guest only gets the
	 *              unchanged series, so the contract cancels such an occurrence with EXDATE instead
	 */
	#[DataProvider('pins')]
	public function testCancelledOverrideWithoutAttendeesIsNotSentToTheGuest(string $major): void {
		$messages = $this->schedule($major, [$this->master(2), $this->override(2, 'T090000', false, ['STATUS:CANCELLED'])], [$this->master(1)]);
		self::assertSame([['REQUEST', self::GUEST, 's1', ['master|FREQ=WEEKLY;COUNT=4||']]], $messages);
	}

	/**
	 * @param string $major server major version
	 * @return void a moved occurrence sends the series and the override together in one REQUEST
	 */
	#[DataProvider('pins')]
	public function testMovedOverrideIsSentWithItsSeries(string $major): void {
		$messages = $this->schedule($major, [$this->master(2), $this->override(2, 'T110000', true)], [$this->master(1)]);
		self::assertSame([['REQUEST', self::GUEST, 's1', ['master|FREQ=WEEKLY;COUNT=4||', '20261209T090000|||']]], $messages);
	}

	/**
	 * @param string $major server major version
	 * @return void an unrelated series edit next to an imported cancelled override stays a REQUEST; Sabre's own
	 *              broker would CANCEL the whole series here, which is why only the server's broker is evidence
	 */
	#[DataProvider('pins')]
	public function testImportedCancelledOverrideDoesNotCancelTheSeries(string $major): void {
		$cancelled = $this->override(1, 'T090000', true, ['STATUS:CANCELLED']);
		$new = [$this->master(2, ['LOCATION:Room 2']), $cancelled];
		$old = [$this->master(1), $cancelled];
		self::assertSame([['REQUEST', self::GUEST, 's1', ['master|FREQ=WEEKLY;COUNT=4||', '20261209T090000|||CANCELLED']]], $this->schedule($major, $new, $old));
		self::assertSame([['CANCEL', self::GUEST, 's1', ['master|||']]], $this->messages((new Broker())->parseEvent(Reader::read($this->ics($new)), [self::ORGANIZER], $this->ics($old))));
	}

	/**
	 * @param string $major server major version
	 * @return void a split yields two message sets: the truncated series (COUNT turned into UNTIL) as a REQUEST of
	 *              the old UID, and the new series as a REQUEST of a new UID starting at SEQUENCE 0
	 */
	#[DataProvider('pins')]
	public function testSplitSendsTheTruncatedAndTheNewSeries(string $major): void {
		$truncated = array_merge(array_diff($this->master(2), ['RRULE:FREQ=WEEKLY;COUNT=4']), ['RRULE:FREQ=WEEKLY;UNTIL=20261216T115959Z']);
		self::assertSame([['REQUEST', self::GUEST, 's1', ['master|FREQ=WEEKLY;UNTIL=20261216T115959Z||']]], $this->schedule($major, [$truncated], [$this->master(1)]));
		$new = array_merge(['UID:s2', 'DTSTAMP:20261117T120000Z', 'SEQUENCE:0', 'DTSTART;TZID=America/Sao_Paulo:20261216T090000',
			'DTEND;TZID=America/Sao_Paulo:20261216T100000', 'SUMMARY:Weekly', 'RRULE:FREQ=WEEKLY;COUNT=2'], $this->people(true));
		$messages = PinnedTipBrokers::create($major)->parseEvent(Reader::read($this->ics([$new])), [self::ORGANIZER], null);
		self::assertSame([['REQUEST', self::GUEST, 's2', ['master|FREQ=WEEKLY;COUNT=2||']]], $this->messages($messages));
		self::assertSame(0, $messages[0]->sequence);
	}

	/**
	 * @param string $major server major version
	 * @return void an attendee changing only the own PARTSTAT produces a REPLY to the organizer and nothing else
	 */
	#[DataProvider('pins')]
	public function testGuestPartstatIsAReplyToTheOrganizer(string $major): void {
		$accepted = array_merge(array_diff($this->master(1), ['ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::GUEST]), ['ATTENDEE;PARTSTAT=ACCEPTED:' . self::GUEST]);
		$messages = PinnedTipBrokers::create($major)->parseEvent(Reader::read($this->ics([$accepted])), [self::GUEST], $this->ics([$this->master(1)]));
		self::assertSame([['REPLY', self::ORGANIZER, 's1', ['master|||']]], $this->messages($messages));
	}

	/**
	 * @return void the pins differ in one place the contract must report honestly: a change outside the
	 *              significant properties (here only the alarm) is significant on NC34 and not on NC35
	 */
	public function testSignificanceOfANonSignificantChangeDiffersBetweenPins(): void {
		$alarm = ['BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:Reminder', 'TRIGGER:-PT30M', 'END:VALARM'];
		$significance = [];
		foreach (['34', '35'] as $major) {
			$messages = PinnedTipBrokers::create($major)->parseEvent(Reader::read($this->ics([$this->master(1, $alarm)])), [self::ORGANIZER], $this->ics([$this->master(1)]));
			self::assertCount(1, $messages);
			$significance[$major] = $messages[0]->significantChange;
		}
		self::assertSame(['34' => true, '35' => false], $significance);
	}

	/**
	 * @param string $major server major version
	 * @param list<list<string>> $new VEVENT bodies after the write
	 * @param list<list<string>> $old VEVENT bodies before the write
	 * @return list<array{string, string, string, list<string>}> the organizer's messages, summarized
	 */
	private function schedule(string $major, array $new, array $old): array {
		return $this->messages(PinnedTipBrokers::create($major)->parseEvent(Reader::read($this->ics($new)), [self::ORGANIZER], $this->ics($old)));
	}

	/**
	 * @param array<int, Message> $messages broker output
	 * @return list<array{string, string, string, list<string>}> method, recipient, UID and, per VEVENT,
	 *                                                        "identity|RRULE|EXDATE|STATUS"
	 */
	private function messages(array $messages): array {
		$out = [];
		foreach ($messages as $message) {
			$events = [];
			foreach ($message->message->select('VEVENT') as $event) {
				$events[] = implode('|', [(string)($event->{'RECURRENCE-ID'} ?? 'master'), (string)($event->RRULE ?? ''), (string)($event->EXDATE ?? ''), (string)($event->STATUS ?? '')]);
			}
			$out[] = [(string)$message->method, (string)$message->recipient, (string)$message->uid, $events];
		}
		return $out;
	}

	/**
	 * @param int $sequence SEQUENCE value
	 * @param list<string> $extra additional content lines
	 * @return list<string> the master VEVENT of a weekly series of four with one guest
	 */
	private function master(int $sequence, array $extra = []): array {
		return array_merge(['UID:s1', 'DTSTAMP:20261117T120000Z', 'SEQUENCE:' . $sequence,
			'DTSTART;TZID=America/Sao_Paulo:20261202T090000', 'DTEND;TZID=America/Sao_Paulo:20261202T100000',
			'SUMMARY:Weekly', 'RRULE:FREQ=WEEKLY;COUNT=4'], $this->people(true), $extra);
	}

	/**
	 * @param int $sequence SEQUENCE value
	 * @param string $start local start time of the 2026-12-09 occurrence, e.g. T110000
	 * @param bool $attendees whether the override keeps the attendee
	 * @param list<string> $extra additional content lines
	 * @return list<string> the override of the second occurrence (RECURRENCE-ID 2026-12-09 09:00 local)
	 */
	private function override(int $sequence, string $start, bool $attendees, array $extra = []): array {
		$end = sprintf('T%02d0000', (int)substr($start, 1, 2) + 1);
		return array_merge(['UID:s1', 'DTSTAMP:20261117T120000Z', 'SEQUENCE:' . $sequence,
			'RECURRENCE-ID;TZID=America/Sao_Paulo:20261209T090000', 'DTSTART;TZID=America/Sao_Paulo:20261209' . $start,
			'DTEND;TZID=America/Sao_Paulo:20261209' . $end, 'SUMMARY:Weekly'], $this->people($attendees), $extra);
	}

	/**
	 * @param bool $attendees whether the guest is invited
	 * @return list<string> ORGANIZER and, when asked, the guest ATTENDEE
	 */
	private function people(bool $attendees): array {
		return $attendees ? ['ORGANIZER:' . self::ORGANIZER, 'ATTENDEE;PARTSTAT=NEEDS-ACTION:' . self::GUEST] : ['ORGANIZER:' . self::ORGANIZER];
	}

	/**
	 * @param list<list<string>> $events VEVENT bodies
	 * @return string the serialized calendar
	 */
	private function ics(array $events): string {
		$lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//MCP for Cloud//recurrence contract//EN'];
		foreach ($events as $event) {
			array_push($lines, 'BEGIN:VEVENT', ...$event);
			$lines[] = 'END:VEVENT';
		}
		$lines[] = 'END:VCALENDAR';
		return implode("\r\n", $lines) . "\r\n";
	}
}
