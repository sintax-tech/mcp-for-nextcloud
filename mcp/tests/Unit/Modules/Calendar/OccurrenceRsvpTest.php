<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\ITip\Message;
use Sabre\VObject\Reader;

/** Native characterization of an attendee answering one original identity, independent of organizer editing. */
final class OccurrenceRsvpTest extends TestCase {
	/** @return iterable<string, array{string, bool}> Both pins, with an existing or newly materialized exception. */
	public static function pins(): iterable {
		foreach (['34', '35'] as $major) {
			yield 'NC' . $major . ' existing exception' => [$major, true];
			yield 'NC' . $major . ' new exception' => [$major, false];
		}
	}

	/**
	 * @param string $major SHA-pinned Nextcloud broker.
	 * @param bool $existing Whether the attendee already has an override for this identity.
	 * @return void Own-PARTSTAT produces a REPLY for the selected identity and does not change the master or another guest.
	 */
	#[DataProvider('pins')]
	public function testNativeReplyBelongsToTheSelectedOccurrence(string $major, bool $existing): void {
		$old = Reader::read(self::ics($existing));
		$before = $old->serialize();
		$new = Reader::read(self::ics(true));
		$events = array_values($new->select('VEVENT'));
		$events[1]->ATTENDEE['PARTSTAT'] = 'ACCEPTED';
		$messages = PinnedTipBrokers::create($major)->parseEvent($new, ['mailto:guest@example.org'], $before);
		self::assertCount(1, $messages);
		$message = array_values($messages)[0];
		self::assertInstanceOf(Message::class, $message);
		self::assertSame('REPLY', $message->method);
		self::assertSame('mailto:owner@example.org', $message->recipient);
		self::assertSame('mailto:guest@example.org', $message->sender);
		$reply = array_values($message->message->select('VEVENT'));
		self::assertCount(1, $reply);
		self::assertSame('rsvp-occurrence', (string)$reply[0]->UID);
		self::assertSame('20260330T090000', $reply[0]->{'RECURRENCE-ID'}->getValue());
		self::assertSame('Europe/Berlin', (string)$reply[0]->{'RECURRENCE-ID'}['TZID']);
		self::assertSame('ACCEPTED', (string)$reply[0]->ATTENDEE['PARTSTAT']);
		self::assertSame('NEEDS-ACTION', (string)$events[0]->ATTENDEE['PARTSTAT']);
		self::assertSame($before, $old->serialize(), 'Deriving an iTIP message never mutates the old stored snapshot');
	}

	/** @param bool $override Whether to include an existing exception. @return string A native invitation with an unchanged master. */
	private static function ics(bool $override): string {
		$people = "ORGANIZER:mailto:owner@example.org\nATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:guest@example.org\n";
		$text = "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//Occurrence RSVP characterization//EN\nBEGIN:VEVENT\n"
			. "UID:rsvp-occurrence\nDTSTAMP:20260301T000000Z\nSEQUENCE:3\nSUMMARY:Invited\n"
			. "DTSTART;TZID=Europe/Berlin:20260316T090000\nDTEND;TZID=Europe/Berlin:20260316T100000\n"
			. "RRULE:FREQ=WEEKLY;COUNT=4\n" . $people . "END:VEVENT\n";
		if ($override) {
			$text .= "BEGIN:VEVENT\nUID:rsvp-occurrence\nDTSTAMP:20260301T000000Z\nSEQUENCE:3\nSUMMARY:Invited\n"
				. "RECURRENCE-ID;TZID=Europe/Berlin:20260330T090000\nDTSTART;TZID=Europe/Berlin:20260330T090000\n"
				. "DTEND;TZID=Europe/Berlin:20260330T100000\n" . $people . "END:VEVENT\n";
		}
		return str_replace("\n", "\r\n", $text . "END:VCALENDAR\n");
	}
}
