<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Deletion\{CancellationReadback, OccurrenceCancellation};
use OCA\Mcp\Modules\Calendar\Locating\{OccurrenceLocator, StoredEvent};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\EventIterator;

/** Replays both native broker messages in order: a following master REQUEST must not restore the cancelled guest date. */
final class OccurrenceCancellationDeliveryTest extends TestCase {
	/** @return iterable<string, array{string, string, bool}> Both pins, every original value type and an existing moved exception. */
	public static function cases(): iterable {
		foreach (['34', '35'] as $major) {
			foreach (['DATE', 'UTC', 'TZID'] as $form) {
				foreach ([false, true] as $existing) { yield 'NC' . $major . ' ' . $form . ($existing ? ' existing' : ' new') => [$major, $form, $existing]; }
			}
		}
	}

	/** @param string $major Fixed native broker. @param string $form DATE, UTC or Europe/Berlin. @param bool $existing Original RID already has a moved component. @return void Owner and guest lose only the selected live occurrence, retaining the old EXDATE and unrelated moved exception. */
	#[DataProvider('cases')]
	public function testDeliveredMessagesCannotRestoreTheSelectedOccurrence(string $major, string $form, bool $existing): void {
		$before = self::calendar($form, $existing);
		$stored = new StoredEvent(1, 'cancel-delivery.ics', '"before"', clone $before);
		$selector = $form === 'DATE' ? '2026-03-30' : ($form === 'TZID' ? '2026-03-30T07:00:00Z' : '2026-03-30T09:00:00Z');
		$selected = (new OccurrenceLocator())->find($stored, $selector);
		$unrelated = array_values($stored->vcalendar->select('VEVENT'))[1]->serialize();
		$oldExdate = $stored->master()->EXDATE->serialize();
		$expected = self::live($before);
		$removed = $form === 'DATE' ? ($existing ? '2026-04-01' : '2026-03-30')
			: ($existing ? '2026-04-01T' : '2026-03-30T') . ($form === 'TZID' ? '07:00:00+00:00' : '09:00:00+00:00');
		$expected = array_values(array_diff($expected, [$removed]));
		self::assertCount(3, $expected);
		self::assertSame('cancelled-override', (new OccurrenceCancellation(new EventBuilder()))->apply($stored, $selected, new DateTimeImmutable('2026-03-02T12:00:00Z')));
		self::assertTrue(CancellationReadback::preserved($before, $stored->vcalendar, 'cancel-delivery', $selected->id, 'cancelled-override', true, $existing));
		$missing = clone $stored->vcalendar;
		$missing->VEVENT->remove(array_values($missing->VEVENT->select('EXDATE'))[0]);
		self::assertFalse(CancellationReadback::preserved($before, $missing, 'cancel-delivery', $selected->id, 'cancelled-override', true, $existing), 'Losing a different imported exclusion is never part of this cancellation');
		$other = clone $stored->vcalendar;
		array_values($other->select('VEVENT'))[1]->SUMMARY = 'Unexpected other override edit';
		self::assertFalse(CancellationReadback::preserved($before, $other, 'cancel-delivery', $selected->id, 'cancelled-override', true, $existing));
		$broker = PinnedTipBrokers::create($major);
		$messages = $broker->parseEvent($stored->vcalendar, ['mailto:owner@example.invalid'], $before->serialize());
		self::assertSame($existing ? ['REQUEST'] : ['CANCEL', 'REQUEST'], array_map(static fn ($message): string => $message->method, array_values($messages)));
		$guest = clone $before;
		foreach ($messages as $message) {
			self::assertSame('mailto:guest@example.invalid', $message->recipient);
			$guest = $broker->processMessage($message, $guest);
			self::assertInstanceOf(VCalendar::class, $guest);
		}
		self::assertSame($expected, self::live($guest), 'Final guest copy after both native messages must exclude the selected occurrence');
		self::assertSame($expected, self::live($stored->vcalendar));
		self::assertSame($unrelated, array_values($stored->vcalendar->select('VEVENT'))[1]->serialize());
		self::assertSame($oldExdate, $stored->master()->EXDATE->serialize(), 'Previously imported EXDATE property remains byte for byte');
		$exdates = array_values($stored->master()->select('EXDATE'));
		self::assertCount($existing ? 1 : 2, $exdates);
		if (!$existing) {
			self::assertSame($selected->id->property()->getValue(), $exdates[1]->getValue());
			foreach (['VALUE', 'TZID'] as $parameter) { self::assertSame((string)$selected->id->property()[$parameter], (string)$exdates[1][$parameter]); }
		}
	}

	/** @param VCalendar $calendar Native parsed owner or guest copy. @return list<string> Live native expansion, sorted by effective starts, without a second recurrence engine. */
	private static function live(VCalendar $calendar): array {
		$iterator = new EventIterator($calendar, 'cancel-delivery'); $starts = []; $limit = 16;
		while ($iterator->valid()) {
			self::assertGreaterThan(0, --$limit);
			$event = $iterator->getEventObject();
			if ((string)$event->STATUS !== 'CANCELLED') {
				$starts[] = $event->DTSTART->hasTime() ? $event->DTSTART->getDateTime()->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)
					: $event->DTSTART->getDateTime()->format('Y-m-d');
			}
			$iterator->next();
		}
		sort($starts); return $starts;
	}

	/** @param string $form Original DATE/TZID/UTC representation. @param bool $existing Include a previously delivered moved exception. @return VCalendar Native parsed imported series, with an older EXDATE and an unrelated moved instance. */
	private static function calendar(string $form, bool $existing): VCalendar {
		$parameters = $form === 'DATE' ? ';VALUE=DATE' : ($form === 'TZID' ? ';TZID=Europe/Berlin' : '');
		$suffix = $form === 'DATE' ? '' : 'T090000' . ($form === 'UTC' ? 'Z' : '');
		$duration = $form === 'DATE' ? 'P1D' : 'PT1H';
		$people = "ORGANIZER:mailto:owner@example.invalid\nATTENDEE;PARTSTAT=ACCEPTED:mailto:guest@example.invalid\n";
		$text = "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//Cancellation delivery//EN\nBEGIN:VEVENT\nUID:cancel-delivery\n"
			. "DTSTAMP:20260301T000000Z\nSEQUENCE:7\nDTSTART$parameters:20260316$suffix\nDURATION:$duration\nRRULE:FREQ=WEEKLY;COUNT=5\n"
			. "EXDATE$parameters:20260323$suffix\nSUMMARY:Invited master\n" . $people . "END:VEVENT\n";
		foreach (['20260406' => '20260407'] + ($existing ? ['20260330' => '20260401'] : []) as $rid => $start) {
			$text .= "BEGIN:VEVENT\nUID:cancel-delivery\nDTSTAMP:20260301T000000Z\nSEQUENCE:9\nRECURRENCE-ID$parameters:$rid$suffix\n"
				. "DTSTART$parameters:$start$suffix\nDURATION:$duration\nSUMMARY:Moved exception\nX-KEEP:$rid\n" . $people . "END:VEVENT\n";
		}
		return Reader::read(str_replace("\n", "\r\n", $text . "END:VCALENDAR\n"));
	}
}
