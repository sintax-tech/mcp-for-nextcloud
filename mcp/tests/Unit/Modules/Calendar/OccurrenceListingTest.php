<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

/** Occurrence identities are useful only if a client can distinguish original starts from moved starts without leaking busy data. */
final class OccurrenceListingTest extends OccurrenceEditingCase {
	/** @return void Listings distinguish a moved override from its original identity and retain the native series pattern. */
	public function testListingNamesOriginalIdentitiesAndExceptionStateAcrossDst(): void {
		$items = $this->items(self::PERSONAL);
		self::assertCount(3, $items);
		self::assertSame(['2026-03-16T08:00:00Z', '2026-03-23T08:00:00Z', '2026-03-30T07:00:00Z'], array_column($items, 'recurrenceId'));
		self::assertSame([false, true, false], array_column($items, 'exception'));
		self::assertSame([false, false, false], array_column($items, 'cancelled'));
		self::assertSame('2026-03-24T11:00:00.000Z', $items[1]['start']);
		foreach ($items as $item) {
			self::assertSame('occurrences', $item['uid']);
			self::assertSame(['rule' => 'FREQ=WEEKLY;COUNT=4', 'dates' => [],
				'exceptDates' => ['2026-04-06T07:00:00+00:00'], 'ends' => true], $item['recurrence']);
		}
	}

	/** @return void Non-recurring events keep their published shape and are not given a fabricated RECURRENCE-ID. */
	public function testSingleEventHasNoRecurrenceIdentity(): void {
		$this->store->objects[1] = [];
		$this->store->addObject(1, 'single.ics', self::ics("UID:single\nDTSTART:20260316T080000Z\nDTEND:20260316T090000Z\nSUMMARY:Single"));
		$items = $this->items(self::PERSONAL);
		self::assertCount(1, $items);
		foreach (['recurrenceId', 'recurrence', 'exception', 'cancelled'] as $field) {
			self::assertArrayNotHasKey($field, $items[0]);
		}
	}

	/** @return void Busy-only instances expose no recurrence pattern, excluded dates, original identity or exception state. */
	public function testConfidentialSeriesHasNoIdentityMetadata(): void {
		$source = str_replace('SUMMARY:Master', "CLASS:CONFIDENTIAL\r\nSUMMARY:Master", $this->store->objects[1]['occurrences.ics']['data']);
		$this->store->addObject(3, 'busy.ics', $source);
		$items = $this->items(self::TEAM);
		self::assertCount(3, $items);
		foreach ($items as $item) {
			self::assertSame('Ocupado', $item['summary']);
			foreach (['recurrenceId', 'recurrence', 'exception', 'cancelled'] as $field) {
				self::assertArrayNotHasKey($field, $item);
			}
		}
	}

	/** @param string $calendar Visible calendar path. @return list<array<string, mixed>> Published items in a bounded window. */
	private function items(string $calendar): array {
		return self::json($this->call('calendar_list_events', ['calendar' => $calendar, 'from' => '2026-03-16', 'to' => '2026-04-07']));
	}
}
