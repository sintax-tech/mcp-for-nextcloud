<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\ITip\Broker;
use Sabre\VObject\ITip\Message;
use Sabre\VObject\Property;
use Sabre\VObject\Reader;

/**
 * The iTIP messages the CalDAV Schedule plugin of server 34.0.4 and 35.0.1 derives from each recurrence write the
 * contract allows. The plugin hands every PUT to its own OCA\DAV\CalDAV\TipBroker, so these cases run the verbatim
 * broker of both pins and compare every content line of every VEVENT sent (only DTSTAMP, which REPLY stamps with
 * the clock, is left out). The MCP builds no iTIP message itself.
 */
final class RecurrenceSchedulingTest extends TestCase {
	/** Organizer address used by every case. */
	private const ORGANIZER = 'mailto:owner@example.org';
	/** Invited attendee address used by every case. */
	private const GUEST = 'mailto:guest@example.org';
	/** RECURRENCE-ID of the second occurrence, the original start in its own TZID. */
	private const RID = 'RECURRENCE-ID;TZID=America/Sao_Paulo:20261209T090000';

	/** @return iterable<string, array{string}> both server pins */
	public static function pins(): iterable {
		yield 'NC34' => ['34'];
		yield 'NC35' => ['35'];
	}

	/**
	 * @param string $major server major version
	 * @return void EXDATE on the master, as Calendar 6.6.2 cancels, sends one REQUEST of the series with the EXDATE
	 */
	#[DataProvider('pins')]
	public function testExdateSendsTheSeriesWithTheExclusion(string $major): void {
		$master = $this->master(2, ['EXDATE;TZID=America/Sao_Paulo:20261209T090000']);
		self::assertSame([$this->expect('REQUEST', self::GUEST, 's1', 2, [$master])], $this->schedule($major, [$master], [$this->master(1)]));
	}

	/**
	 * @param string $major server major version
	 * @return void cancelling with a NEW STATUS:CANCELLED override that keeps the attendees sends a CANCEL of that
	 *              instance only, and the series REQUEST no longer carries it
	 */
	#[DataProvider('pins')]
	public function testNewCancelledOverrideCancelsOneInstance(string $major): void {
		$cancelled = $this->override(2, 'T090000', true, ['STATUS:CANCELLED']);
		self::assertSame([
			$this->expect('CANCEL', self::GUEST, 's1', 2, [$cancelled]),
			$this->expect('REQUEST', self::GUEST, 's1', 2, [$this->master(2)]),
		], $this->schedule($major, [$this->master(2), $cancelled], [$this->master(1)]));
	}

	/**
	 * @param string $major server major version
	 * @return void cancelling an override that ALREADY exists sends no CANCEL: the broker only cancels instances
	 *              that are new to the object, so the guest gets one REQUEST whose override says STATUS:CANCELLED
	 */
	#[DataProvider('pins')]
	public function testExistingOverrideCancelledIsARequest(string $major): void {
		$cancelled = $this->override(2, 'T110000', true, ['STATUS:CANCELLED']);
		self::assertSame(
			[$this->expect('REQUEST', self::GUEST, 's1', 2, [$this->master(2), $cancelled])],
			$this->schedule($major, [$this->master(2), $cancelled], [$this->master(1), $this->override(1, 'T110000', true)]),
		);
	}

	/**
	 * @param string $major server major version
	 * @return void an override that drops the attendees is invisible to the broker, so the guest only gets the
	 *              unchanged series; the contract therefore keeps the instance's attendees on a cancelled override
	 */
	#[DataProvider('pins')]
	public function testCancelledOverrideWithoutAttendeesIsNotSentToTheGuest(string $major): void {
		$messages = $this->schedule($major, [$this->master(2), $this->override(2, 'T090000', false, ['STATUS:CANCELLED'])], [$this->master(1)]);
		self::assertSame([$this->expect('REQUEST', self::GUEST, 's1', 2, [$this->master(2)])], $messages);
	}

	/**
	 * @param string $major server major version
	 * @return void a moved occurrence sends the series and the override, with its new times, in one REQUEST
	 */
	#[DataProvider('pins')]
	public function testMovedOverrideIsSentWithItsSeries(string $major): void {
		$moved = $this->override(2, 'T110000', true);
		self::assertSame([$this->expect('REQUEST', self::GUEST, 's1', 2, [$this->master(2), $moved])], $this->schedule($major, [$this->master(2), $moved], [$this->master(1)]));
	}

	/**
	 * @param string $major server major version
	 * @return void an unrelated series edit next to an imported cancelled override stays a REQUEST; Sabre's own
	 *              broker would CANCEL the whole series here, which is why only the server's broker is evidence
	 */
	#[DataProvider('pins')]
	public function testImportedCancelledOverrideDoesNotCancelTheSeries(string $major): void {
		$cancelled = $this->override(1, 'T090000', true, ['STATUS:CANCELLED']);
		$master = $this->master(2, ['LOCATION:Room 2']);
		self::assertSame([$this->expect('REQUEST', self::GUEST, 's1', 2, [$master, $cancelled])], $this->schedule($major, [$master, $cancelled], [$this->master(1), $cancelled]));
		$plain = $this->messages((new Broker())->parseEvent(Reader::read($this->ics([$master, $cancelled])), [self::ORGANIZER], $this->ics([$this->master(1), $cancelled])));
		self::assertSame(['CANCEL', self::GUEST, 's1'], array_slice($plain[0], 0, 3));
		self::assertNotContains(self::RID, $plain[0][4][0]);
	}

	/**
	 * @param string $major server major version
	 * @return void a split yields two message sets: the truncated series (COUNT turned into UNTIL) as a REQUEST of
	 *              the old UID, and the new series as a REQUEST of a new UID starting at SEQUENCE 0
	 */
	#[DataProvider('pins')]
	public function testSplitSendsTheTruncatedAndTheNewSeries(string $major): void {
		$truncated = $this->master(2, [], 'RRULE:FREQ=WEEKLY;UNTIL=20261216T115959Z');
		self::assertSame([$this->expect('REQUEST', self::GUEST, 's1', 2, [$truncated])], $this->schedule($major, [$truncated], [$this->master(1)]));
		$new = array_merge(['UID:s2', 'DTSTAMP:20261117T120000Z', 'SEQUENCE:0', 'DTSTART;TZID=America/Sao_Paulo:20261216T090000',
			'DTEND;TZID=America/Sao_Paulo:20261216T100000', 'SUMMARY:Weekly', 'RRULE:FREQ=WEEKLY;COUNT=2'], $this->people(true));
		$messages = $this->messages(PinnedTipBrokers::create($major)->parseEvent(Reader::read($this->ics([$new])), [self::ORGANIZER], null));
		self::assertSame([$this->expect('REQUEST', self::GUEST, 's2', 0, [$new])], $messages);
	}

	/**
	 * @param string $major server major version
	 * @return void an attendee changing only the own PARTSTAT produces a REPLY to the organizer with that answer
	 */
	#[DataProvider('pins')]
	public function testGuestPartstatIsAReplyToTheOrganizer(string $major): void {
		$accepted = array_merge(array_slice($this->master(1), 0, 8), ['ATTENDEE;PARTSTAT=ACCEPTED:' . self::GUEST]);
		$messages = $this->messages(PinnedTipBrokers::create($major)->parseEvent(Reader::read($this->ics([$accepted])), [self::GUEST], $this->ics([$this->master(1)])));
		self::assertSame([$this->expect('REPLY', self::ORGANIZER, 's1', 1, [array_merge(array_slice($accepted, 0, 6), array_slice($accepted, 7))])], $messages);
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
	 * @return void corrupting any field the cases rely on (dates, TZID, SUMMARY, PARTSTAT, SEQUENCE, UID) makes the
	 *              comparison fail, so a broker that sent such a message could not pass
	 */
	public function testComparisonRejectsCorruptedMessages(): void {
		$moved = $this->override(2, 'T110000', true);
		$expected = [$this->expect('REQUEST', self::GUEST, 's1', 2, [$this->master(2), $moved])];
		$corruptions = [
			'start year' => static fn (VEvent $event) => $event->DTSTART->setValue('19991209T110000'),
			'end time' => static fn (VEvent $event) => $event->DTEND->setValue('20261209T130000'),
			'start TZID' => static fn (VEvent $event) => $event->DTSTART->offsetUnset('TZID'),
			'identity type' => static fn (VEvent $event) => $event->{'RECURRENCE-ID'}->offsetSet('VALUE', 'DATE'),
			'summary' => static fn (VEvent $event) => $event->SUMMARY->setValue('Other'),
			'partstat' => static fn (VEvent $event) => $event->ATTENDEE->offsetSet('PARTSTAT', 'DECLINED'),
			'sequence' => static fn (VEvent $event) => $event->SEQUENCE->setValue('7'),
			'uid' => static fn (VEvent $event) => $event->UID->setValue('other'),
		];
		foreach ($corruptions as $name => $corrupt) {
			$messages = PinnedTipBrokers::create('35')->parseEvent(Reader::read($this->ics([$this->master(2), $moved])), [self::ORGANIZER], $this->ics([$this->master(1)]));
			$corrupt($messages[0]->message->select('VEVENT')[1]);
			self::assertNotSame($expected, $this->messages($messages), $name);
		}
	}

	/**
	 * @return void bytes that differ from the pin are refused before evaluation, so no class is declared from them
	 */
	public function testLoaderRefusesBytesThatDifferFromThePin(): void {
		$sources = json_decode((string)file_get_contents(__DIR__ . '/../../../fixtures/calendar-recurrence-native/sources.json'), true, 512, JSON_THROW_ON_ERROR);
		$pin = $sources['server']['35']['files']['apps/dav/lib/CalDAV/TipBroker.php']['sha256'];
		$source = (string)file_get_contents(__DIR__ . '/../../../fixtures/calendar-recurrence-native/35/apps/dav/lib/CalDAV/TipBroker.php');
		$tampered = str_replace("'LOCATION',", "'LOCATION', 'X-TAMPERED',", $source);
		self::assertNotSame($source, $tampered);
		try {
			PinnedTipBrokers::declare('99', $tampered, $pin);
			self::fail('Tampered TipBroker bytes were accepted');
		} catch (RuntimeException $refusal) {
			self::assertStringContainsString('differs from its pin', $refusal->getMessage());
		}
		self::assertFalse(class_exists(PinnedTipBrokers::className('99'), false));
	}

	/**
	 * @param string $major server major version
	 * @param list<list<string>> $new VEVENT bodies after the write
	 * @param list<list<string>> $old VEVENT bodies before the write
	 * @return list<array{string, string, string, int, list<list<string>>}> the organizer's messages, summarized
	 */
	private function schedule(string $major, array $new, array $old): array {
		return $this->messages(PinnedTipBrokers::create($major)->parseEvent(Reader::read($this->ics($new)), [self::ORGANIZER], $this->ics($old)));
	}

	/**
	 * @param array<int, Message> $messages broker output
	 * @return list<array{string, string, string, int, list<list<string>>}> method, recipient, UID, SEQUENCE and the
	 *                                                                     content lines of each VEVENT sent
	 */
	private function messages(array $messages): array {
		$out = [];
		foreach ($messages as $message) {
			$events = [];
			foreach ($message->message->select('VEVENT') as $event) {
				$lines = [];
				foreach ($event->children() as $child) {
					if ($child instanceof Property && $child->name !== 'DTSTAMP') {
						$lines[] = rtrim(str_replace("\r\n ", '', $child->serialize()), "\r\n");
					}
				}
				$events[] = $lines;
			}
			$out[] = [(string)$message->method, (string)$message->recipient, (string)$message->uid, (int)$message->sequence, $events];
		}
		return $out;
	}

	/**
	 * @param string $method expected iTIP method
	 * @param string $recipient expected recipient
	 * @param string $uid expected UID
	 * @param int $sequence expected SEQUENCE
	 * @param list<list<string>> $events VEVENT bodies expected in the message
	 * @return array{string, string, string, int, list<list<string>>} the summary the message must match
	 */
	private function expect(string $method, string $recipient, string $uid, int $sequence, array $events): array {
		$lines = array_map(static fn (array $event): array => array_values(array_filter($event, static fn (string $line): bool => !str_starts_with($line, 'DTSTAMP:'))), $events);
		return [$method, $recipient, $uid, $sequence, $lines];
	}

	/**
	 * @param int $sequence SEQUENCE value
	 * @param list<string> $extra additional content lines
	 * @param string $rule RRULE line
	 * @return list<string> the master VEVENT of a weekly series with one guest
	 */
	private function master(int $sequence, array $extra = [], string $rule = 'RRULE:FREQ=WEEKLY;COUNT=4'): array {
		return array_merge(['UID:s1', 'DTSTAMP:20261117T120000Z', 'SEQUENCE:' . $sequence,
			'DTSTART;TZID=America/Sao_Paulo:20261202T090000', 'DTEND;TZID=America/Sao_Paulo:20261202T100000',
			'SUMMARY:Weekly', $rule], $this->people(true), $extra);
	}

	/**
	 * @param int $sequence SEQUENCE value
	 * @param string $start local start time of the 2026-12-09 occurrence, e.g. T110000
	 * @param bool $attendees whether the override keeps the attendee
	 * @param list<string> $extra additional content lines
	 * @return list<string> the override of the second occurrence
	 */
	private function override(int $sequence, string $start, bool $attendees, array $extra = []): array {
		$end = sprintf('T%02d0000', (int)substr($start, 1, 2) + 1);
		return array_merge(['UID:s1', 'DTSTAMP:20261117T120000Z', 'SEQUENCE:' . $sequence, self::RID,
			'DTSTART;TZID=America/Sao_Paulo:20261209' . $start, 'DTEND;TZID=America/Sao_Paulo:20261209' . $end,
			'SUMMARY:Weekly'], $this->people($attendees), $extra);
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
