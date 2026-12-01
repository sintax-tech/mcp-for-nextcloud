<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Deletion\OccurrenceCancellation;
use OCA\Mcp\Modules\Calendar\Locating\{OccurrenceLocator, StoredEvent};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** Native pinned brokers decide CANCEL versus REQUEST; no message is sent or manufactured by this test. */
final class OccurrenceCancellationSchedulingTest extends TestCase {
	/** @return iterable<string, array{string, bool}> Supported native brokers and both forms of the selected instance. */
	public static function cases(): iterable {
		foreach (['34', '35'] as $major) {
			yield 'NC' . $major . ' new exception' => [$major, false];
			yield 'NC' . $major . ' existing exception' => [$major, true];
		}
	}

	/** @param string $major SHA-pinned native broker. @param bool $existing Whether the RID already has an override. @return void New cancelled override produces its own CANCEL; existing cancelled override stays an honest REQUEST. */
	#[DataProvider('cases')]
	public function testNativeSchedulingMethodNamesTheCorrectInstance(string $major, bool $existing): void {
		$before = self::ics($existing);
		$stored = new StoredEvent(1, 'cancel-native.ics', '"old"', Reader::read($before));
		$selected = (new OccurrenceLocator())->find($stored, '2026-03-30T07:00:00Z');
		(new OccurrenceCancellation(new EventBuilder()))->apply($stored, $selected, new \DateTimeImmutable('2026-03-02T12:00:00Z'));
		$messages = PinnedTipBrokers::create($major)->parseEvent($stored->vcalendar, ['mailto:owner@example.invalid'], $before);
		$cancel = array_values(array_filter($messages, static fn ($message): bool => $message->method === 'CANCEL'));
		if (!$existing) {
			self::assertCount(1, $cancel);
			$events = array_values($cancel[0]->message->select('VEVENT'));
			self::assertCount(1, $events);
			self::assertSame('cancel-native', (string)$events[0]->UID);
			self::assertSame('20260330T090000', $events[0]->{'RECURRENCE-ID'}->getValue());
			self::assertSame('Europe/Berlin', (string)$events[0]->{'RECURRENCE-ID'}['TZID']);
			self::assertSame('mailto:guest@example.invalid', $cancel[0]->recipient);
		} else {
			self::assertSame([], $cancel);
			$request = array_values(array_filter($messages, static fn ($message): bool => $message->method === 'REQUEST'));
			self::assertCount(1, $request);
			$events = array_values(array_filter($request[0]->message->select('VEVENT'), static fn ($event): bool => isset($event->{'RECURRENCE-ID'})));
			self::assertCount(1, $events);
			self::assertSame('20260330T090000', $events[0]->{'RECURRENCE-ID'}->getValue());
			self::assertSame('CANCELLED', (string)$events[0]->STATUS);
		}
	}

	/** @return iterable<string, array{string}> No alternate-version production logic is introduced. */
	public static function pins(): iterable { yield 'NC34' => ['34']; yield 'NC35' => ['35']; }

	/** @param string $major SHA-pinned native broker. @return void Removing an override and adding EXDATE does not guarantee CANCEL while that attendee remains on the master. */
	#[DataProvider('pins')]
	public function testRemovingOverrideWithExdateStillUsesARequestForTheMasterGuest(string $major): void {
		$before = self::ics(true); $calendar = Reader::read($before);
		foreach ($calendar->select('VEVENT') as $event) {
			if (isset($event->{'RECURRENCE-ID'})) { $calendar->remove($event); }
			else { $event->add('EXDATE', '20260330T090000', ['TZID' => 'Europe/Berlin']); }
		}
		$messages = PinnedTipBrokers::create($major)->parseEvent($calendar, ['mailto:owner@example.invalid'], $before);
		self::assertCount(1, $messages);
		$message = array_values($messages)[0];
		self::assertSame('REQUEST', $message->method);
		self::assertSame('20260330T090000', $message->message->VEVENT->EXDATE->getValue());
	}

	/** @param bool $override Include an existing invited occurrence with a moved current start. @return string Complete imported invitation. */
	private static function ics(bool $override): string {
		$people = "ORGANIZER:mailto:owner@example.invalid\nATTENDEE;PARTSTAT=ACCEPTED:mailto:guest@example.invalid\n";
		$text = "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//Cancellation scheduling//EN\nBEGIN:VEVENT\n"
			. "UID:cancel-native\nDTSTAMP:20260301T000000Z\nSEQUENCE:7\nSUMMARY:Invited\n"
			. "DTSTART;TZID=Europe/Berlin:20260316T090000\nDTEND;TZID=Europe/Berlin:20260316T100000\nRRULE:FREQ=WEEKLY;COUNT=4\n" . $people . "END:VEVENT\n";
		if ($override) {
			$text .= "BEGIN:VEVENT\nUID:cancel-native\nDTSTAMP:20260301T000000Z\nSEQUENCE:9\nSUMMARY:Moved\n"
				. "RECURRENCE-ID;TZID=Europe/Berlin:20260330T090000\nDTSTART;TZID=Europe/Berlin:20260401T090000\n"
				. "DTEND;TZID=Europe/Berlin:20260401T100000\nX-CLIENT:keep\n" . $people . "END:VEVENT\n";
		}
		return str_replace("\n", "\r\n", $text . "END:VCALENDAR\n");
	}
}
