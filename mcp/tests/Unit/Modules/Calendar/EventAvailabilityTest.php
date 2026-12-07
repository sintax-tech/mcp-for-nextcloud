<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Availability at the public tool boundary and in the CalDAV bytes written by the Calendar handlers. */
final class EventAvailabilityTest extends OccurrenceEditingCase {
	/** @return void The create plan and the native PUT agree on a non-blocking event. */
	public function testCreateFree(): void {
		$args = $this->createArguments() + ['availability' => 'free'];
		$preview = $this->registry->call('calendar_create_event', $args, 'alice');
		self::assertStringContainsString('- Availability: Free', $preview['content'][0]['text']);
		$this->assertNoWrites();
		$result = self::json($this->registry->call('calendar_create_event', $args + ['confirm' => true], 'alice'));
		self::assertSame('free', $result['availability']);
		self::assertStringContainsString("TRANSP:TRANSPARENT\r\n", $this->dav->calls[0][1][2]);
	}

	/** @return void A change to busy alone writes explicit OPAQUE with optimistic concurrency. */
	public function testUpdateOnlyAvailability(): void {
		$this->seedSingle('TRANSPARENT');
		$args = ['calendar' => self::PERSONAL, 'uid' => 'single', 'availability' => 'busy'];
		$preview = $this->registry->call('calendar_update_event', $args, 'alice');
		self::assertStringContainsString('- Availability: Free → Busy', $preview['content'][0]['text']);
		$this->assertNoWrites();
		$result = self::json($this->registry->call('calendar_update_event', $args + ['confirm' => true], 'alice'));
		self::assertSame('busy', $result['availability']);
		self::assertSame('Original', $result['summary']);
		self::assertNotEmpty($this->dav->calls[0][1][2]);
		self::assertStringContainsString("TRANSP:OPAQUE\r\n", $this->dav->calls[0][1][3]);
	}

	/** @return void Omission preserves the stored property and never adds it to newly created events. */
	public function testOmissionPreservesTransparency(): void {
		$created = self::json($this->registry->call('calendar_create_event', $this->createArguments() + ['confirm' => true], 'alice'));
		$this->seedSingle('TRANSPARENT');
		$args = ['calendar' => self::PERSONAL, 'uid' => 'single', 'summary' => 'Edited'];
		$preview = $this->registry->call('calendar_update_event', $args, 'alice');
		self::assertArrayNotHasKey('availabilityChange', self::json($preview));
		$updated = self::json($this->registry->call('calendar_update_event', $args + ['confirm' => true], 'alice'));
		self::assertStringNotContainsString('TRANSP:', $this->dav->calls[0][1][2]);
		self::assertStringContainsString("TRANSP:TRANSPARENT\r\n", $this->dav->calls[1][1][3]);
		self::assertSame('busy', $created['availability']);
		self::assertSame('free', $updated['availability']);
	}

	/** @return void Public list items expose both an imported transparent event and the RFC default. */
	public function testListReportsAvailabilityWithBusyDefault(): void {
		$this->seedSingle();
		$this->store->addObject(1, 'free.ics', self::ics("UID:free\nDTSTART:20260312T150000Z\nDTEND:20260312T160000Z\nTRANSP:TRANSPARENT"));
		$items = self::json($this->registry->call('calendar_list_events', [
			'calendar' => self::PERSONAL, 'from' => '2026-03-12', 'to' => '2026-03-13',
		], 'alice'));
		self::assertSame(['single' => 'busy', 'free' => 'free'], array_column($items, 'availability', 'uid'));
	}

	/** @return void Whole-series edits include overrides, with no additional grant when only availability changes. */
	public function testSeriesUpdatesMasterAndOverrides(): void {
		$this->recurrenceGrants = [];
		$calendar = $this->stored();
		$calendar->add('VEVENT', ['UID' => 'occurrences', 'RECURRENCE-ID' => '20260330T070000Z',
			'DTSTART' => '20260330T080000Z', 'DTEND' => '20260330T090000Z', 'TRANSP' => 'OPAQUE']);
		$this->store->addObject(1, 'occurrences.ics', $calendar->serialize());
		$args = ['calendar' => self::PERSONAL, 'uid' => 'occurrences', 'availability' => 'free'];
		$preview = $this->registry->call('calendar_update_event', $args, 'alice');
		self::assertStringContainsString('- Availability: Busy → Free', $preview['content'][0]['text']);
		self::assertStringContainsString('- Occurrence overrides affected: 2', $preview['content'][0]['text']);
		self::assertSame(2, self::json($preview)['availabilityChange']['overridesAffected']);
		$this->assertNoWrites();
		self::assertSame('free', self::json($this->registry->call('calendar_update_event', $args + ['confirm' => true], 'alice'))['availability']);
		self::assertSame('TRANSPARENT', (string)$this->master($this->stored())->TRANSP);
		self::assertSame('TRANSPARENT', (string)$this->override($this->stored(), '2026-03-23T08:00:00Z')->TRANSP);
		self::assertSame('TRANSPARENT', (string)$this->override($this->stored())->TRANSP);
		self::assertArrayNotHasKey('availabilityChange', self::json($this->registry->call('calendar_update_event', $args, 'alice')));
	}

	/** @return void The plan still reports a delta when the master is already free and the override is busy. */
	public function testSeriesPlanReportsOverrideOnlyChange(): void {
		$calendar = $this->stored();
		$this->master($calendar)->TRANSP = 'TRANSPARENT';
		$this->store->addObject(1, 'occurrences.ics', $calendar->serialize());
		$preview = $this->registry->call('calendar_update_event', [
			'calendar' => self::PERSONAL, 'uid' => 'occurrences', 'availability' => 'free',
		], 'alice');
		self::assertStringContainsString('- Availability: Free', $preview['content'][0]['text']);
		self::assertStringContainsString('- Occurrence overrides affected: 1', $preview['content'][0]['text']);
		$this->assertNoWrites();
	}

	/** @return void Selecting one original occurrence leaves the master and unrelated override intact. */
	public function testOccurrenceOnlyAvailability(): void {
		$args = $this->arguments(['availability' => 'free']);
		$preview = $this->registry->call('calendar_update_event', $args, 'alice');
		self::assertStringContainsString('- Availability: Busy → Free', $preview['content'][0]['text']);
		self::assertStringNotContainsString('Occurrence overrides affected', $preview['content'][0]['text']);
		$this->assertNoWrites();
		$result = self::json($this->registry->call('calendar_update_event', $args + ['confirm' => true], 'alice'));
		self::assertSame('applied', $result['occurrenceReceipt']['status']);
		self::assertSame('free', $result['availability']);
		self::assertSame('TRANSPARENT', (string)$this->override($this->stored())->TRANSP);
		self::assertFalse(isset($this->master($this->stored())->TRANSP));
		self::assertFalse(isset($this->override($this->stored(), '2026-03-23T08:00:00Z')->TRANSP));
	}

	/** @return void The update tool alters only the new segment when splitting the series. */
	public function testAvailabilityAppliesOnlyToNewSegment(): void {
		$this->recurrenceGrants = ['edit', 'create', 'recurrence', 'series.split'];
		$this->store->addObject(1, 'split.ics', SeriesSplitCalendars::weekly());
		$args = ['calendar' => self::PERSONAL, 'uid' => 'split', 'splitFrom' => SeriesSplitCalendars::CUT, 'availability' => 'free'];
		$preview = $this->registry->call('calendar_update_event', $args, 'alice');
		self::assertSame(1, self::json($preview)['availabilityChange']['overridesAffected']);
		self::assertStringContainsString('- Availability: Busy → Free', $preview['content'][0]['text']);
		$this->assertNoWrites();

		$receipt = self::json($this->registry->call('calendar_update_event', $args + ['confirm' => true], 'alice'))['splitReceipt'];
		self::assertSame('applied', $receipt['status']);
		$new = $this->store->objects[1][$receipt['newSeries']['uri']]['data'];
		self::assertSame(2, substr_count($new, "TRANSP:TRANSPARENT\r\n"));
		self::assertStringNotContainsString('TRANSP:', $this->store->objects[1]['split.ics']['data']);
	}

	/** @return iterable<string, array{string, mixed}> Invalid variants exercised on both schema entry points. */
	public static function invalidValues(): iterable {
		yield 'create unknown value' => ['calendar_create_event', 'secret-input'];
		yield 'update unknown value' => ['calendar_update_event', 'secret-input'];
		yield 'update uppercase' => ['calendar_update_event', 'FREE'];
		yield 'update explicit null' => ['calendar_update_event', null];
	}

	/** @param string $tool Public write tool. @param mixed $value Invalid argument. @return void Validation rejects before any calendar I/O. */
	#[DataProvider('invalidValues')]
	public function testInvalidEnumIsRefusedBeforeCalendarIo(string $tool, mixed $value): void {
		$this->store->failure = new \RuntimeException('Calendar storage must not be reached');
		$args = $tool === 'calendar_create_event' ? $this->createArguments() : ['calendar' => self::PERSONAL, 'uid' => 'single'];
		try {
			$this->registry->call($tool, $args + ['availability' => $value, 'confirm' => true], 'alice');
			self::fail('Expected a schema validation error');
		} catch (ArgumentValidationException $error) {
			self::assertSame('Invalid argument: availability', $error->getMessage());
		}
		self::assertSame([], $this->scope->asked);
		$this->assertNoWrites();
	}

	/** @return iterable<string, array{string}> Each existing admission guard answers as it does for a missing item. */
	public static function restrictions(): iterable {
		yield 'calendar outside resource scope' => ['scope'];
		yield 'protected series' => ['series'];
		yield 'protected override in whole-series edit' => ['override'];
		yield 'protected selected occurrence' => ['selected'];
	}

	/** @param string $restriction Existing guard under test. @return void Both proposal and effect preserve the generic refusal. */
	#[DataProvider('restrictions')]
	public function testAvailabilityRespectsAdmission(string $restriction): void {
		$args = ['calendar' => self::PERSONAL, 'uid' => 'occurrences', 'availability' => 'free'];
		$missing = ['calendar' => self::PERSONAL, 'uid' => 'missing', 'availability' => 'free'];
		if ($restriction === 'scope') {
			$this->scope->restrict('calendar', ['2']);
			$missing['calendar'] = '/remote.php/dav/calendars/alice/missing/';
		} else {
			$series = EventExclusionIdentity::personal('alice', 'occurrences');
			$rid = $restriction === 'selected' ? self::RID : '2026-03-23T08:00:00Z';
			$identity = $restriction === 'series' ? $series : new OccurrenceExclusionIdentity($series, OccurrenceRecurrenceId::instant(new DateTimeImmutable($rid)));
			$this->eventPolicyRaw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
			if ($restriction === 'selected') {
				$args['recurrenceId'] = $missing['recurrenceId'] = $rid;
			}
		}
		$control = array_replace($missing, ['summary' => 'Control']);
		unset($control['availability']);
		foreach ([false, true] as $confirm) {
			$expected = $this->registry->call('calendar_update_event', $control + ['confirm' => $confirm], 'alice');
			self::assertTrue($expected['isError']);
			self::assertSame($expected, $this->registry->call('calendar_update_event', $args + ['confirm' => $confirm], 'alice'));
		}
		$this->assertNoWrites();
	}

	/** @return array{calendar:string, summary:string, start:string, end:string} Valid single-event inputs. */
	private function createArguments(): array {
		return ['calendar' => self::PERSONAL, 'summary' => 'Meeting', 'start' => '2026-03-12T10:00:00Z', 'end' => '2026-03-12T11:00:00Z'];
	}

	/** @param string|null $transp Imported TRANSP value or property absence. @return void Seeds a simple event. */
	private function seedSingle(?string $transp = null): void {
		$this->store->addObject(1, 'single.ics', self::ics("UID:single\nSUMMARY:Original\nDTSTART:20260312T130000Z\nDTEND:20260312T140000Z"
			. ($transp === null ? '' : "\nTRANSP:" . $transp)));
	}
}
