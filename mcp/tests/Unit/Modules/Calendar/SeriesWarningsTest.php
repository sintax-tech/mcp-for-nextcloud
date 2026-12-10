<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestCase;

/**
 * The plan of a new series checks collisions and free/busy on each occurrence Sabre expands, with its own time, never
 * on the start of the master alone and never on an excluded occurrence, names the occurrence of each timed warning and
 * says how many occurrences were checked.
 */
final class SeriesWarningsTest extends CalendarTestCase {
	/** Mondays 16, 23 and 30 March 2026 at 09:00 in São Paulo (12:00 UTC) with Carla, the 30th left out. */
	private const SERIES = [
		'calendar' => self::PERSONAL, 'summary' => 'Treino', 'start' => '2026-03-16T09:00:00-03:00', 'end' => '2026-03-16T10:00:00-03:00',
		'timeZone' => 'America/Sao_Paulo', 'attendees' => ['carla'],
		'recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 3, 'exceptDates' => ['2026-03-30T09:00:00-03:00']],
	];

	/**
	 * @return void a conflict and a busy guest on the second occurrence are reported with its date, the excluded
	 *              occurrence is neither reported nor asked about, and the scope names the two occurrences checked
	 */
	public function testWarningsFollowTheEffectiveOccurrences(): void {
		$this->calendarGrants = ['read', 'create', 'edit', 'delete'];
		$this->store->addObject(1, 'dentist.ics', self::ics("UID:dentist\nSUMMARY:Dentista\nDTSTART:20260323T123000Z\nDTEND:20260323T133000Z"));
		$this->store->addObject(1, 'cancelled-day.ics', self::ics("UID:cancelled-day\nSUMMARY:Feriado\nDTSTART:20260330T120000Z\nDTEND:20260330T130000Z"));
		$this->busyBlocks = ['carla@example.invalid' => [['2026-03-23T12:00:00Z', '2026-03-23T13:00:00Z']]];
		$plan = $this->module->preview('calendar_create_event', self::SERIES, 'alice');
		$byType = [];
		foreach ($plan['warnings'] as $warning) {
			$byType[$warning['type']][] = $warning['message'];
		}
		$prefix = RecurrenceMessages::onOccurrence('2026-03-23 09:00', '');
		self::assertCount(1, $byType['collision']);
		self::assertStringStartsWith($prefix, $byType['collision'][0]);
		self::assertStringContainsString('Dentista', $byType['collision'][0]);
		self::assertCount(1, $byType['busy']);
		self::assertStringStartsWith($prefix, $byType['busy'][0]);
		self::assertStringNotContainsString('Feriado', implode("\n", array_column($plan['warnings'], 'message')));
		self::assertSame([RecurrenceMessages::warningScope(2, false)], $byType['recurrence_warning_scope']);
		self::assertSame([['2026-03-16T12:00:00Z', '2026-03-16T13:00:00Z'], ['2026-03-23T12:00:00Z', '2026-03-23T13:00:00Z']], $this->availabilityAsked);
		$this->assertNoWrites();
	}

	/**
	 * @return void an endless series is checked on its first occurrences only, and the plan says so
	 */
	public function testEndlessSeriesDeclaresItsScope(): void {
		$this->calendarGrants = ['read', 'create', 'edit', 'delete'];
		$plan = $this->module->preview('calendar_create_event', ['recurrence' => ['frequency' => 'DAILY']] + self::SERIES, 'alice');
		self::assertContains(RecurrenceMessages::warningScope(10, true), array_column($plan['warnings'], 'message'));
		self::assertCount(10, $this->availabilityAsked);
	}

	/**
	 * @return void changing a stored series compares each occurrence with the one it replaces: Carla, busy only in the
	 *              series' own second slot, is no conflict when the count grows or the duration stretches, nor in a changed
	 *              occurrence with its own participants, while a busy slot of the new fourth occurrence still is
	 */
	public function testChangedSeriesIsComparedWithItsOwnOccurrences(): void {
		$this->calendarGrants = ['read', 'create', 'edit', 'delete'];
		$override = "BEGIN:VEVENT\nUID:own\nDTSTAMP:20260301T120000Z\nRECURRENCE-ID;TZID=America/Sao_Paulo:20260330T090000\nDTSTART;TZID=America/Sao_Paulo:20260330T110000\nDTEND;TZID=America/Sao_Paulo:20260330T120000\nSUMMARY:Treino (moved)\nORGANIZER:mailto:alice@example.invalid\nATTENDEE:mailto:carla@example.invalid\nEND:VEVENT";
		$this->store->addObject(1, 'own.ics', self::ics("UID:own\nDTSTAMP:20260301T120000Z\nDTSTART;TZID=America/Sao_Paulo:20260316T090000\nDTEND;TZID=America/Sao_Paulo:20260316T100000\nSUMMARY:Treino\nRRULE:FREQ=WEEKLY;COUNT=3;BYDAY=MO\nORGANIZER:mailto:alice@example.invalid\nATTENDEE:mailto:carla@example.invalid", $override));
		$this->busyBlocks = ['carla@example.invalid' => [['2026-03-23T12:00:00Z', '2026-03-23T13:00:00Z'], ['2026-03-30T14:00:00Z', '2026-03-30T15:00:00Z']]];
		$base = ['calendar' => self::PERSONAL, 'uid' => 'own'];
		$busy = fn (array $plan): array => array_values(array_filter(array_column(array_filter($plan['warnings'], static fn (array $w): bool => in_array($w['type'], ['busy', 'collision'], true)), 'message')));
		self::assertSame([], $busy($this->module->preview('calendar_update_event', $base + ['recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 3]], 'alice')));
		self::assertSame([], $busy($this->module->preview('calendar_update_event', $base + ['end' => '2026-03-16T10:30:00-03:00'], 'alice')));
		$this->busyBlocks['carla@example.invalid'][] = ['2026-04-06T12:00:00Z', '2026-04-06T13:00:00Z'];
		$grown = $busy($this->module->preview('calendar_update_event', $base + ['recurrence' => ['frequency' => 'WEEKLY', 'byDay' => ['MO'], 'count' => 4]], 'alice'));
		self::assertCount(1, $grown);
		self::assertStringStartsWith(RecurrenceMessages::onOccurrence('2026-04-06 09:00', ''), $grown[0]);
		$this->assertNoWrites();
	}

	/**
	 * @return void a single event keeps exactly the warnings it had, without a scope
	 */
	public function testSingleEventWarningsAreUnchanged(): void {
		$this->store->addObject(1, 'dentist.ics', self::ics("UID:dentist\nSUMMARY:Dentista\nDTSTART:20260316T123000Z\nDTEND:20260316T133000Z"));
		$plan = $this->module->preview('calendar_create_event', array_diff_key(self::SERIES, ['recurrence' => true]), 'alice');
		$types = array_column($plan['warnings'], 'type');
		self::assertContains('collision', $types);
		self::assertNotContains('recurrence_warning_scope', $types);
		foreach ($plan['warnings'] as $warning) {
			self::assertStringNotContainsString(RecurrenceMessages::onOccurrence('', ''), $warning['message']);
		}
	}
}
