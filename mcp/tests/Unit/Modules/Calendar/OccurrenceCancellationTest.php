<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Deletion\OccurrenceCancellation;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{LocatedOccurrence, OccurrenceLocator, StoredEvent};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\EventIterator;

/** Cancellation changes one original identity, keeps the DAV object and never leaves a finite series empty. */
final class OccurrenceCancellationTest extends TestCase {
	/** Exact source refusal must guide the user to the existing whole-series deletion flow. */
	private const LAST = 'This is the last remaining occurrence of the finite series. Use calendar_delete_event to delete the whole series instead.';

	/** @return iterable<string, array{string, string, string, string}> DATE, UTC and DST-spanning TZID original identities. */
	public static function forms(): iterable {
		yield 'DATE' => [';VALUE=DATE', '20260316', '2026-03-30', 'EXDATE;VALUE=DATE:20260330'];
		yield 'UTC' => ['', '20260316T090000Z', '2026-03-30T09:00:00Z', 'EXDATE:20260330T090000Z'];
		yield 'TZID after DST' => [';TZID=Europe/Berlin', '20260316T090000', '2026-03-30T07:00:00Z', 'EXDATE;TZID=Europe/Berlin:20260330T090000'];
	}

	/** @param string $parameters DTSTART value type/timezone. @param string $start Stored original start. @param string $selector Original public identity. @param string $exdate Expected typed exclusion. @return void Uninvited cancellation excludes exactly one date and preserves all unrelated data. */
	#[DataProvider('forms')]
	public function testUninvitedOccurrenceUsesTypedExdate(string $parameters, string $start, string $selector, string $exdate): void {
		$stored = $this->stored($parameters, $start);
		$master = $stored->master();
		$alarm = $master->VALARM->serialize();
		$id = (new OccurrenceLocator())->find($stored, $selector);
		$before = $this->live($stored);
		self::assertSame('exdate', $this->cancel($stored, $id));
		self::assertStringContainsString($exdate . "\r\n", $master->serialize());
		self::assertSame($alarm, $master->VALARM->serialize());
		self::assertSame('kept', (string)$master->{'X-IMPORT'});
		self::assertSame('FREQ=WEEKLY;COUNT=4', (string)$master->RRULE);
		self::assertSame('cancel-one', (string)$master->UID);
		self::assertSame(array_values(array_diff($before, [$id->id->value()])), $this->live($stored));
	}

	/** @return void The first original start may be excluded while the remaining instances keep their identities. */
	public function testFirstOccurrenceCanBeCancelledWithoutDeletingTheObject(): void {
		$stored = $this->stored();
		$selected = (new OccurrenceLocator())->find($stored, '2026-03-16T08:00:00Z');
		self::assertSame('exdate', $this->cancel($stored, $selected));
		self::assertCount(1, $stored->vcalendar->select('VEVENT'));
		self::assertSame('20260316T090000', $stored->master()->DTSTART->getValue());
		self::assertCount(3, $this->live($stored));
	}

	/** @return void A newly cancelled invited instance keeps its people and excludes only its original master date for the following native REQUEST. */
	public function testInvitedInstanceKeepsAttendeesAndExcludesItsOriginalMasterDate(): void {
		$stored = $this->stored(people: true);
		$before = $stored->master()->serialize();
		$selected = (new OccurrenceLocator())->find($stored, '2026-03-30T07:00:00Z');
		$people = $selected->event->ATTENDEE->serialize();
		self::assertSame('cancelled-override', $this->cancel($stored, $selected));
		self::assertSame('20260330T090000', $stored->master()->EXDATE?->getValue());
		self::assertSame('Europe/Berlin', (string)$stored->master()->EXDATE['TZID']);
		$projection = clone $stored->master(); unset($projection->EXDATE);
		foreach (['SEQUENCE', 'DTSTAMP', 'LAST-MODIFIED'] as $name) { unset($projection->{$name}); }
		$original = \Sabre\VObject\Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" . $before . "END:VCALENDAR\r\n")->VEVENT;
		foreach (['SEQUENCE', 'DTSTAMP', 'LAST-MODIFIED'] as $name) { unset($original->{$name}); }
		self::assertSame($original->serialize(), $projection->serialize());
		self::assertSame(8, (int)(string)$stored->master()->SEQUENCE);
		self::assertSame('20260301T120000Z', $stored->master()->DTSTAMP->getValue());
		self::assertSame('CANCELLED', (string)$selected->event->STATUS);
		self::assertSame($people, $selected->event->ATTENDEE->serialize());
		self::assertSame('RECURRENCE-ID;TZID=Europe/Berlin:20260330T090000' . "\r\n", $selected->event->{'RECURRENCE-ID'}->serialize());
		self::assertCount(2, $stored->vcalendar->select('VEVENT'));
		self::assertCount(3, $this->live($stored));
	}

	/** @return void Existing moved override uses its RID, preserves imported fields/reminders/people and is updated in place. */
	public function testExistingInvitedOverrideIsCancelledInPlace(): void {
		$stored = $this->stored(people: true);
		$selected = (new OccurrenceLocator())->find($stored, '2026-03-30T07:00:00Z');
		$selected->event->DTSTART->setValue('20260401T090000');
		$selected->event->add('X-OVERRIDE', 'preserved');
		$selected->event->{'RECURRENCE-ID'}->setValue('20260330T070000Z');
		unset($selected->event->{'RECURRENCE-ID'}['TZID']);
		$selected->event->{'RECURRENCE-ID'}['X-KEEP'] = 'identity-parameter';
		$stored->vcalendar->add($selected->event);
		$existing = new LocatedOccurrence($selected->id, $selected->event, true);
		$master = $stored->master()->serialize();
		$alarm = $existing->event->VALARM->serialize();
		self::assertSame('cancelled-override', $this->cancel($stored, $existing));
		self::assertCount(2, $stored->vcalendar->select('VEVENT'));
		self::assertSame($master, $stored->master()->serialize());
		self::assertSame('preserved', (string)$existing->event->{'X-OVERRIDE'});
		self::assertSame('20260330T090000', $existing->event->{'RECURRENCE-ID'}->getValue());
		self::assertSame('Europe/Berlin', (string)$existing->event->{'RECURRENCE-ID'}['TZID']);
		self::assertSame('identity-parameter', (string)$existing->event->{'RECURRENCE-ID'}['X-KEEP']);
		self::assertSame('20260401T090000', $existing->event->DTSTART->getValue());
		self::assertSame($alarm, $existing->event->VALARM->serialize());
		self::assertSame('CANCELLED', (string)$existing->event->STATUS);
	}

	/** @return void Already-cancelled imported override is an explicit no-op, with no timestamp or sequence mutation. */
	public function testAlreadyCancelledOverrideIsUnchanged(): void {
		$stored = $this->stored(people: true);
		$selected = (new OccurrenceLocator())->find($stored, '2026-03-30T07:00:00Z');
		$selected->event->STATUS = 'CANCELLED';
		$stored->vcalendar->add($selected->event);
		$existing = new LocatedOccurrence($selected->id, $selected->event, true);
		$before = $stored->vcalendar->serialize();
		self::assertSame('already-cancelled', $this->cancel($stored, $existing));
		self::assertSame($before, $stored->vcalendar->serialize());
	}

	/** @return iterable<string, array{string, string}> A one-instance bound and a larger bound with all siblings already excluded. */
	public static function lastInstances(): iterable {
		yield 'COUNT one' => ['FREQ=WEEKLY;COUNT=1', ''];
		yield 'UNTIL first' => ['FREQ=WEEKLY;UNTIL=20260316T080000Z', ''];
		yield 'COUNT with excluded siblings' => ['FREQ=WEEKLY;COUNT=3', 'EXDATE;TZID=Europe/Berlin:20260323T090000,20260330T090000'];
	}

	/** @param string $rule Finite original rule. @param string $extra Additional exclusions. @return void Refusal happens before modifying even the in-memory proposal. */
	#[DataProvider('lastInstances')]
	public function testLastRemainingFiniteInstanceIsRefused(string $rule, string $extra): void {
		$stored = $this->stored(rule: $rule, extra: $extra);
		$selected = (new OccurrenceLocator())->find($stored, '2026-03-16T08:00:00Z');
		$before = $stored->vcalendar->serialize();
		$this->expectException(CalendarException::class);
		$this->expectExceptionMessage(self::LAST);
		try { $this->cancel($stored, $selected); } finally { self::assertSame($before, $stored->vcalendar->serialize()); }
	}

	/** @return void An endless rule is not scanned to its end or mistaken for a last occurrence. */
	public function testEndlessSeriesDoesNotBecomeALastInstanceRefusal(): void {
		$stored = $this->stored(rule: 'FREQ=WEEKLY');
		$selected = (new OccurrenceLocator())->find($stored, '2026-03-30T07:00:00Z');
		self::assertSame('exdate', $this->cancel($stored, $selected));
		self::assertSame('FREQ=WEEKLY', (string)$stored->master()->RRULE);
	}

	/** @param StoredEvent $stored In-memory proposal. @param LocatedOccurrence $selected Admitted original instance. @return string Cancellation mode for the plan/receipt; there is no DAV object in this unit test. */
	private function cancel(StoredEvent $stored, LocatedOccurrence $selected): string {
		return (new OccurrenceCancellation(new EventBuilder()))->apply($stored, $selected, new DateTimeImmutable('2026-03-01T12:00:00Z'));
	}

	/** @param string $parameters DTSTART representation. @param string $start Original start. @param string $rule Recurrence rule. @param string $extra Imported properties. @param bool $people Include organizer and attendee. @return StoredEvent Native-parsed, externally supplied series. */
	private function stored(string $parameters = ';TZID=Europe/Berlin', string $start = '20260316T090000', string $rule = 'FREQ=WEEKLY;COUNT=4', string $extra = '', bool $people = false): StoredEvent {
		$duration = $parameters === ';VALUE=DATE' ? 'P1D' : 'PT1H';
		$text = "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//Cancellation tests//EN\nX-ROOT:kept\nBEGIN:VEVENT\n"
			. "UID:cancel-one\nDTSTAMP:20260301T000000Z\nSEQUENCE:7\nDTSTART$parameters:$start\nDURATION:$duration\nRRULE:$rule\nSUMMARY:Imported\nX-IMPORT:kept\n"
			. ($people ? "ORGANIZER:mailto:owner@example.invalid\nATTENDEE;PARTSTAT=ACCEPTED:mailto:guest@example.invalid\n" : '')
			. $extra . "\nBEGIN:VALARM\nACTION:DISPLAY\nTRIGGER:-PT15M\nDESCRIPTION:Keep reminder\nEND:VALARM\nEND:VEVENT\nEND:VCALENDAR\n";
		return new StoredEvent(1, 'cancel-one.ics', '"old"', Reader::read(str_replace("\n", "\r\n", $text)));
	}

	/** @param StoredEvent $stored Small bounded fixture only. @return list<string> Visible native-expanded original identities, independent of the cancellation algorithm. */
	private function live(StoredEvent $stored): array {
		$iterator = new EventIterator($stored->vcalendar, 'cancel-one'); $values = [];
		while ($iterator->valid()) {
			$event = $iterator->getEventObject();
			if ((string)$event->STATUS !== 'CANCELLED') {
				$property = $event->{'RECURRENCE-ID'} ?? $event->DTSTART;
				$values[] = $property->hasTime() ? $property->getDateTime()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') : $property->getDateTime()->format('Y-m-d');
			}
			$iterator->next();
		}
		return $values;
	}
}
