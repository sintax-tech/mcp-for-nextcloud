<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestCase;
use Sabre\VObject\Component\{VCalendar, VEvent};
use Sabre\VObject\Reader;

/** An imported series crossing DST, with an unrelated moved exception and two distinct reminder kinds. */
abstract class OccurrenceEditingCase extends CalendarTestCase {
	/** Original start of the third instance, after the Berlin DST transition. */
	protected const RID = '2026-03-30T07:00:00Z';

	/** @return void The fixture grants all three operations explicitly; each refusal test can revoke one. */
	protected function setUp(): void {
		$this->recurrenceGrants = ['edit', 'recurrence', 'occurrence.edit'];
		parent::setUp();
		Translator::reset();
		$this->seed();
	}

	/** @param string $people Optional native ORGANIZER/ATTENDEE properties. @return void Replaces only the fixture's object. */
	protected function seed(string $people = ''): void {
		$this->store->addObject(1, 'occurrences.ics', self::ics("UID:occurrences\nDTSTAMP:20260301T000000Z\nSEQUENCE:7\n"
			. "DTSTART;TZID=Europe/Berlin:20260316T090000\nDTEND;TZID=Europe/Berlin:20260316T100000\n"
			. "RRULE:FREQ=WEEKLY;COUNT=4\nEXDATE;TZID=Europe/Berlin:20260406T090000\nSUMMARY:Master\n"
			. "DESCRIPTION:Series description\nLOCATION:Office\nX-CLIENT:master-extension\n" . $people
			. "BEGIN:VALARM\nACTION:DISPLAY\nTRIGGER:-PT15M\nDESCRIPTION:Original reminder\nEND:VALARM\n"
			. "BEGIN:VALARM\nACTION:AUDIO\nTRIGGER:-PT3M\nX-CLIENT:audio-extension\nEND:VALARM",
			"BEGIN:VEVENT\nUID:occurrences\nDTSTAMP:20260302T000000Z\nSEQUENCE:12\n"
			. "RECURRENCE-ID;TZID=Europe/Berlin:20260323T090000\nDTSTART:20260324T110000Z\nDTEND:20260324T120000Z\n"
			. "SUMMARY:External moved occurrence\nX-CLIENT:external-exception\nEND:VEVENT"));
	}

	/** @param array<string, mixed> $changes New fields. @return array<string, mixed> Existing tool with the original selector. */
	protected function arguments(array $changes = []): array {
		return $changes + ['calendar' => self::PERSONAL, 'uid' => 'occurrences', 'recurrenceId' => self::RID];
	}

	/** @return VCalendar Independent read of what the fake DAV pipeline stored, never the prepared object. */
	protected function stored(): VCalendar {
		return Reader::read($this->store->objects[1]['occurrences.ics']['data']);
	}

	/** @param VCalendar $calendar Parsed readback. @return VEvent The master, independent of component order. */
	protected function master(VCalendar $calendar): VEvent {
		foreach ($calendar->select('VEVENT') as $event) {
			if (!isset($event->{'RECURRENCE-ID'})) { return $event; }
		}
		self::fail('The stored master disappeared');
	}

	/** @param VCalendar $calendar Parsed readback. @param string $instant Original UTC identity. @return VEvent Exactly one override. */
	protected function override(VCalendar $calendar, string $instant = self::RID): VEvent {
		$matches = [];
		foreach ($calendar->select('VEVENT') as $event) {
			if (isset($event->{'RECURRENCE-ID'}) && $event->{'RECURRENCE-ID'}->getDateTime()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') === $instant) { $matches[] = $event; }
		}
		self::assertCount(1, $matches, 'A single original identity must never produce duplicate exceptions');
		return $matches[0];
	}
}
