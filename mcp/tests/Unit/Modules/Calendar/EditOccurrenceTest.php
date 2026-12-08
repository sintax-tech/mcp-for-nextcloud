<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\VObject\Reader;

/** The existing update tool changes exactly one original identity; both preview and receipt describe that instance. */
final class EditOccurrenceTest extends OccurrenceEditingCase {
	/** @return void The first guests on a series without an organizer can be added to one occurrence. */
	public function testFirstGuestsOnAnOccurrenceWithoutOrganizer(): void {
		$master = $this->master($this->stored())->serialize();
		$this->call('calendar_update_event', $this->arguments(['attendees' => ['carla']]));
		$written = $this->stored();
		self::assertSame($master, $this->master($written)->serialize());
		$override = $this->override($written);
		self::assertSame('mailto:carla@example.invalid', (string)$override->ATTENDEE);
		self::assertSame('mailto:alice@example.invalid', (string)$override->ORGANIZER);
		self::assertCount(1, $this->dav->calls);
	}

	/** @return iterable<string, array{bool}> Locations of the organizer on an uninvited series. */
	public static function foreignOrganizerLocation(): iterable {
		yield 'inherited from master' => [true];
		yield 'on selected exception' => [false];
	}

	/** @param bool $inherited Where the organizer is stored. @return void New external invitations require an acting organizer. */
	#[DataProvider('foreignOrganizerLocation')]
	public function testForeignOrganizerRefusesFirstOccurrenceGuests(bool $inherited): void {
		$this->externalGuestsGranted = true;
		[$arguments] = $this->foreignOrganizerOccurrence($inherited);
		$before = $this->store->objects[1]['occurrences.ics'];
		self::assertToolError(
			$this->call('calendar_update_event', $arguments + ['attendees' => ['carla'], 'external_guests' => ['outside@example.net']]),
			\OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages::notOrganizer(),
		);
		self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
		$this->assertNoWrites();
	}

	/** @param bool $inherited Where the organizer is stored. @return void Legacy attendees preserve a foreign organizer on uninvited series. */
	#[DataProvider('foreignOrganizerLocation')]
	public function testFirstInternalOccurrenceGuestsPreserveForeignOrganizer(bool $inherited): void {
		[$arguments, $originalOrganizer] = $this->foreignOrganizerOccurrence($inherited);
		$master = $this->master($this->stored())->serialize();
		$item = self::json($this->call('calendar_update_event', $arguments + ['attendees' => ['carla']]));
		self::assertSame($arguments['recurrenceId'], $item['recurrenceId']);
		$written = $this->stored();
		self::assertSame($master, $this->master($written)->serialize());
		$overrides = array_values(array_filter($written->select('VEVENT'), static fn ($event): bool => isset($event->{'RECURRENCE-ID'})));
		self::assertCount($inherited ? 2 : 1, $overrides);
		$edited = $overrides[array_key_last($overrides)];
		self::assertSame($originalOrganizer, $edited->ORGANIZER->serialize());
		self::assertSame('mailto:carla@example.invalid', (string)$edited->ATTENDEE);
		self::assertCount(1, $this->dav->calls);
	}

	/** @param bool $inherited Organizer on the master or on the selected exception. @return array{array<string,mixed>, string} Request target and expected organizer line. */
	private function foreignOrganizerOccurrence(bool $inherited): array {
		$organizer = "ORGANIZER;CN=Dave Lima:mailto:dave@example.invalid";
		if ($inherited) {
			$this->seed($organizer . "\n");
			return [$this->arguments(), $organizer . "\r\n"];
		}
		$calendar = $this->stored();
		$calendar->select('VEVENT')[1]->add('ORGANIZER', 'mailto:dave@example.invalid', ['CN' => 'Dave Lima']);
		$this->store->addObject(1, 'occurrences.ics', $calendar->serialize());
		return [$this->arguments(['recurrenceId' => '2026-03-23T08:00:00Z']), $organizer . "\r\n"];
	}

	/** @return void The selected path cannot bypass the native preflight introduced by the series runtime proof. */
	public function testNativeCapacityRefusalPrecedesOccurrencePlanAndEffect(): void {
		$draft = $this->writeHandlers['calendar_update_event'];
		$occurrence = (new \ReflectionProperty($draft, 'occurrences'))->getValue($draft);
		$capacity = $this->createMock(\OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity::class);
		$capacity->expects(self::exactly(2))->method('assertWritable')->willThrowException(
			\OCA\Mcp\Modules\Calendar\Failures\CalendarException::blocked(RecurrenceCapacityTest::LIMIT));
		(new \ReflectionProperty($occurrence, 'capacity'))->setValue($occurrence, $capacity);
		$before = $this->store->objects[1]['occurrences.ics'];
		$args = $this->arguments(['summary' => 'Only this occurrence']);
		try {
			$this->approval->preview('calendar_update_event', $draft, $args, 'alice');
			self::fail('A selected-occurrence preview bypassed native capacity');
		} catch (\OCA\Mcp\Modules\Calendar\Failures\CalendarException $refusal) {
			self::assertSame(RecurrenceCapacityTest::LIMIT, $refusal->getMessage());
		}
		self::assertToolError($this->call('calendar_update_event', $args), RecurrenceCapacityTest::LIMIT);
		self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
		self::assertSame([], $this->dav->calls);
	}

	/** @return void The component editor itself changes only the selected node before any DAV or approval wiring exists. */
	public function testComponentEditorPreservesTheOtherStoredComponents(): void {
		$stored = new \OCA\Mcp\Modules\Calendar\Locating\StoredEvent(1, 'occurrences.ics', '"old"', $this->stored());
		$before = array_map(static fn ($event): string => $event->serialize(), $stored->vcalendar->select('VEVENT'));
		$selected = (new \OCA\Mcp\Modules\Calendar\Locating\OccurrenceLocator())->find($stored, self::RID);
		$editor = new \OCA\Mcp\Modules\Calendar\Editing\OccurrenceEdit(new \OCA\Mcp\Modules\Calendar\Composing\EventBuilder(),
			new \OCA\Mcp\Modules\Calendar\Composing\DateInput(),
			new \OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver($this->createMock(\OCP\IUserManager::class)), RecurrenceDoubles::guests($this, new \OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver($this->createMock(\OCP\IUserManager::class))));
		$editor->apply($stored, $selected, ['summary' => 'One node'], 'alice', new \DateTimeImmutable(self::NOW));
		$events = array_values($stored->vcalendar->select('VEVENT'));
		self::assertCount(3, $events);
		self::assertSame($before[0], $events[0]->serialize());
		self::assertSame($before[1], $events[1]->serialize());
		self::assertSame('One node', (string)$events[2]->SUMMARY);
		self::assertSame('8', (string)$events[2]->SEQUENCE);
		self::assertSame("RECURRENCE-ID;TZID=Europe/Berlin:20260330T090000\r\n", $events[2]->{'RECURRENCE-ID'}->serialize());
		self::assertSame([], $this->dav->calls);
	}

	/** @return void A preview shows the selected instance across DST and does not write or describe the master as changed. */
	public function testPreviewDescribesTheSelectedOccurrenceWithoutWriting(): void {
		$before = $this->store->objects[1]['occurrences.ics'];
		$args = $this->arguments(['start' => '2026-04-01T14:00:00Z', 'end' => '2026-04-01T15:00:00Z',
			'summary' => 'One changed occurrence', 'alarms' => [['minutesBefore' => 20]]]);
		$plan = $this->approval->preview('calendar_update_event', $this->writeHandlers['calendar_update_event'], $args, 'alice');
		self::assertSame(self::RID, $plan['recurrenceId']);
		self::assertSame('2026-03-30T07:00:00+00:00', $plan['before']['start']);
		self::assertSame('2026-04-01T14:00:00+00:00', $plan['after']['start']);
		self::assertSame('One changed occurrence', $plan['after']['summary']);
		self::assertSame('occurrence', $plan['alarmChange']['scope']);
		self::assertSame(-900, $plan['alarmChange']['before'][0]['offsetSeconds']);
		self::assertSame(-1200, $plan['alarmChange']['after'][0]['offsetSeconds']);
		$rendered = $this->module->renderPlan('calendar_update_event', $plan);
		self::assertStringContainsString('Original occurrence selected', $rendered);
		self::assertStringContainsString(self::RID, $rendered);
		self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
		self::assertSame([], $this->dav->calls);
	}

	/** @return void A sibling instance of the same UID remains a collision; only the selected original slot is excluded. */
	public function testMovingOntoAnotherOccurrenceOfTheSameSeriesWarns(): void {
		$args = $this->arguments(['start' => '2026-03-24T11:00:00Z', 'end' => '2026-03-24T12:00:00Z']);
		$plan = $this->approval->preview('calendar_update_event', $this->writeHandlers['calendar_update_event'], $args, 'alice');
		self::assertContains('collision', array_column($plan['warnings'], 'type'));
		self::assertSame([], $this->dav->calls);
	}

	/** @return void Extending the selected occurrence does not report its own original slot as another event. */
	public function testSelectedOriginalSlotIsExcludedFromItsOwnCollisionCheck(): void {
		$args = $this->arguments(['end' => '2026-03-30T08:30:00Z']);
		$plan = $this->approval->preview('calendar_update_event', $this->writeHandlers['calendar_update_event'], $args, 'alice');
		self::assertNotContains('collision', array_column($plan['warnings'] ?? [], 'type'));
		self::assertSame([], $this->dav->calls);
	}

	/** @return void A single PUT keeps the master and unrelated imported override byte-for-byte and returns the selected readback. */
	public function testTimingTextAndAlarmsChangeOnlyTheSelectedOccurrence(): void {
		$before = $this->stored();
		$master = $this->master($before)->serialize();
		$other = $before->select('VEVENT')[1]->serialize();
		$etag = $this->store->objects[1]['occurrences.ics']['etag'];
		$item = self::json($this->call('calendar_update_event', $this->arguments([
			'start' => '2026-04-01T14:00:00Z', 'end' => '2026-04-01T15:30:00Z', 'summary' => 'Occurrence title',
			'location' => 'Other room', 'description' => 'Only this one', 'alarms' => [['minutesBefore' => 20]],
		])));
		$written = $this->stored();
		self::assertSame($master, $this->master($written)->serialize());
		self::assertSame($other, $written->select('VEVENT')[1]->serialize());
		self::assertCount(3, $written->select('VEVENT'));
		$changed = $this->override($written);
		self::assertSame("RECURRENCE-ID;TZID=Europe/Berlin:20260330T090000\r\n", $changed->{'RECURRENCE-ID'}->serialize());
		self::assertSame('Occurrence title', (string)$changed->SUMMARY);
		self::assertSame('Other room', (string)$changed->LOCATION);
		self::assertSame('Only this one', (string)$changed->DESCRIPTION);
		self::assertSame('master-extension', (string)$changed->{'X-CLIENT'});
		self::assertSame('8', (string)$changed->SEQUENCE);
		self::assertEqualsCanonicalizing(['DISPLAY', 'AUDIO'], array_values(array_map(static fn ($a): string => (string)$a->ACTION, $changed->select('VALARM'))));
		self::assertFalse(isset($changed->RRULE) || isset($changed->RDATE) || isset($changed->EXDATE));
		self::assertCount(1, $this->dav->calls);
		self::assertSame('update', $this->dav->calls[0][0]);
		self::assertSame($etag, $this->dav->calls[0][1][2]);
		self::assertFalse($this->dav->calls[0][1][4]);
		self::assertSame('occurrences', $item['uid']);
		self::assertSame(self::RID, $item['recurrenceId']);
		self::assertSame('2026-04-01T14:00:00.000Z', $item['start']);
		self::assertSame($this->store->objects[1]['occurrences.ics']['etag'], $item['etag']);
		self::assertSame('occurrence', $item['alarmReceipt']['scope']);
		self::assertSame('applied', $item['alarmReceipt']['status']);
	}

	/** @return void A moved imported override is edited in place using the original instant, including equivalent selector offsets. */
	public function testExistingMovedOverrideIsUpdatedWithoutDuplication(): void {
		$before = $this->stored();
		$other = $before->select('VEVENT')[1];
		$other->{'RECURRENCE-ID'}->setValue('20260330T090000');
		$this->store->objects[1]['occurrences.ics']['data'] = $before->serialize();
		$item = self::json($this->call('calendar_update_event', $this->arguments(['recurrenceId' => '2026-03-30T10:00:00+03:00', 'summary' => 'First edit'])));
		self::assertSame(self::RID, $item['recurrenceId']);
		self::assertSame('2026-03-24T11:00:00.000Z', $item['start']);
		self::json($this->call('calendar_update_event', $this->arguments(['summary' => 'Second edit'])));
		$written = $this->stored();
		self::assertCount(2, $written->select('VEVENT'));
		self::assertSame('Second edit', (string)$this->override($written)->SUMMARY);
		self::assertSame('external-exception', (string)$this->override($written)->{'X-CLIENT'});
		self::assertSame('Master', (string)$this->master($written)->SUMMARY);
	}

	/** @return void DATE identity stays DATE when one instance is moved to another civil day. */
	public function testAllDayOccurrenceKeepsItsOriginalDateIdentity(): void {
		$this->store->addObject(1, 'occurrences.ics', self::ics("UID:occurrences\nDTSTAMP:20260301T000000Z\nSEQUENCE:1\n"
			. "DTSTART;VALUE=DATE:20260316\nDTEND;VALUE=DATE:20260317\nRRULE:FREQ=WEEKLY;COUNT=4\nSUMMARY:Days"));
		$item = self::json($this->call('calendar_update_event', $this->arguments(['recurrenceId' => '2026-03-30',
			'start' => '2026-04-02', 'end' => '2026-04-04', 'summary' => 'Two days'])));
		self::assertSame('2026-03-30', $item['recurrenceId']);
		self::assertSame('2026-04-02', $item['start']);
		self::assertTrue($item['allDay']);
		$written = $this->stored();
		self::assertSame('20260316', $this->master($written)->DTSTART->getValue());
		$events = array_values($written->select('VEVENT'));
		self::assertSame('DATE', (string)$events[1]->{'RECURRENCE-ID'}['VALUE']);
		self::assertSame('20260330', $events[1]->{'RECURRENCE-ID'}->getValue());
	}

	/** @return void Scheduler parameters in the receipt come from the selected override read back after plugins. */
	public function testSchedulingReceiptReadsTheOverrideRatherThanTheMaster(): void {
		$this->seed("ORGANIZER:mailto:alice@example.invalid\nATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:bob@example.invalid\n");
		$this->dav->schedule = static function (string $ics): string {
			$calendar = Reader::read($ics);
			foreach ($calendar->select('VEVENT') as $event) {
				if (isset($event->{'RECURRENCE-ID'}) && $event->{'RECURRENCE-ID'}->getValue() === '20260330T090000') {
					$event->ATTENDEE['SCHEDULE-STATUS'] = '1.2;Native instance status';
				}
			}
			return $calendar->serialize();
		};
		$item = self::json($this->call('calendar_update_event', $this->arguments(['summary' => 'Send this update', 'send_invitations' => true])));
		self::assertTrue($this->dav->calls[0][1][4]);
		self::assertSame('1.2;Native instance status', $item['scheduling']['participants'][0]['scheduleStatus']);
		self::assertNull($this->master($this->stored())->ATTENDEE['SCHEDULE-STATUS']);
	}

	/** @return void The result reports the observed component and declares a partial write when a plugin rewrites it. */
	public function testReadbackDisagreementDoesNotEchoTheProposalAsSuccess(): void {
		$this->dav->schedule = static function (string $ics): string {
			$calendar = Reader::read($ics);
			foreach ($calendar->select('VEVENT') as $event) {
				if (isset($event->{'RECURRENCE-ID'}) && $event->{'RECURRENCE-ID'}->getValue() === '20260330T090000') {
					$event->SUMMARY = 'Observed server value';
				}
			}
			return $calendar->serialize();
		};
		$item = self::json($this->call('calendar_update_event', $this->arguments(['summary' => 'Requested value', 'send_invitations' => true])));
		self::assertSame('Observed server value', $item['summary']);
		self::assertSame('partial', $item['occurrenceReceipt']['status']);
		self::assertTrue($item['occurrenceReceipt']['otherComponentsUnchanged']);
		self::assertCount(1, $this->dav->calls);
	}

	/** @return void An uncertain write result gives the known identities, never a fabricated observed snapshot or an automatic retry. */
	public function testUncertainWriteResultHasNoFabricatedSnapshotOrRetry(): void {
		$this->dav->failureFor['update'] = new \RuntimeException('Transport result unavailable');
		$result = $this->call('calendar_update_event', $this->arguments(['summary' => 'Uncertain']));
		self::assertTrue($result['isError']);
		$item = $result['structuredContent'] ?? json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('occurrences', $item['uid']);
		self::assertSame(self::RID, $item['recurrenceId']);
		self::assertSame('uncertain', $item['occurrenceReceipt']['status']);
		self::assertNull($item['occurrenceReceipt']['otherComponentsUnchanged']);
		self::assertArrayNotHasKey('start', $item);
		self::assertCount(1, $this->dav->calls);
	}
}
