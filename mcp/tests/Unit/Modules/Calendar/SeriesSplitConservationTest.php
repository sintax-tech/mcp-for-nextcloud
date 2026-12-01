<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

/** Independent parses of stored readbacks prove nominal identity conservation, separately from document/proposal equality. */
final class SeriesSplitConservationTest extends SeriesSplitWriteCase {
	/** @return void The actual old/new objects partition the original nominal set across DST, exclusions and moved overrides. */
	public function testReadbackSetsPartitionTheOriginalWhenThePatternIsUnchanged(): void {
		$item = self::json($this->runSplit()); self::assertSame('applied', $item['splitReceipt']['status']);
		$original = SeriesSplitCalendars::read($this->original->vcalendar->serialize());
		$old = SeriesSplitCalendars::read($this->store->objects[1]['split.ics']['data']);
		$new = SeriesSplitCalendars::read($this->store->objects[1]['new-split.ics']['data']);
		$left = SeriesSplitCalendars::instances($old); $right = SeriesSplitCalendars::instances($new);
		self::assertSame(['2026-03-16T08:00:00Z', '2026-03-23T08:00:00Z'], $left);
		self::assertSame(['2026-03-30T07:00:00Z', '2026-04-13T07:00:00Z', '2026-04-20T07:00:00Z'], $right);
		self::assertSame([], array_values(array_intersect($left, $right)));
		$all = [...$left, ...$right]; sort($all); self::assertSame(SeriesSplitCalendars::instances($original), $all);
		$overrides = [...SeriesSplitCalendars::overrides($old), ...SeriesSplitCalendars::overrides($new)]; sort($overrides);
		self::assertSame(['2026-03-23T08:00:00Z', '2026-04-13T07:00:00Z'], $overrides);
		self::assertSame(SeriesSplitCalendars::overrides($original), $overrides);
	}

	/** @return void An intentional recurrence edit changes only the new tail; the migrated snapshot still identifies the untouched original partition. */
	public function testReadbackUsesTheExplicitNewPatternWithoutInventingLossInTheOriginalPrefix(): void {
		$this->recurrenceGrants = ['edit', 'create', 'recurrence', 'series.split'];
		$this->store->addObject(1, 'split.ics', SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260301T000000Z\n"
			. "DTSTART;VALUE=DATE:20260401\nDTEND;VALUE=DATE:20260402\nRRULE:FREQ=DAILY;COUNT=6\nSUMMARY:Changed pattern"));
		$prepared = $this->writeHandlers['calendar_update_event']->prepare(['calendar' => self::PERSONAL, 'uid' => 'split',
			'splitFrom' => '2026-04-03', 'recurrence' => ['frequency' => 'DAILY', 'interval' => 2, 'count' => 3]], 'alice');
		$context = $prepared->split; $item = self::json($prepared->dispatch());
		self::assertSame('applied', $item['splitReceipt']['status']);
		$old = SeriesSplitCalendars::read($this->store->objects[1]['split.ics']['data']);
		$new = SeriesSplitCalendars::read($this->store->objects[1][$context->uri]['data']);
		self::assertSame(['2026-04-01', '2026-04-02'], SeriesSplitCalendars::instances($old));
		self::assertSame(['2026-04-03', '2026-04-05', '2026-04-07'], SeriesSplitCalendars::instances($new));
		self::assertSame(SeriesSplitCalendars::instances(SeriesSplitCalendars::read($context->series->serialize())), SeriesSplitCalendars::instances($new));
		$beforeTail = SeriesSplitCalendars::instances(SeriesSplitCalendars::read($context->migratedSeries->serialize()));
		self::assertSame(['2026-04-03', '2026-04-04', '2026-04-05', '2026-04-06'], $beforeTail);
		$original = SeriesSplitCalendars::read($prepared->before->vcalendar->serialize());
		self::assertSame(SeriesSplitCalendars::instances($original), [...SeriesSplitCalendars::instances($old), ...$beforeTail]);
		self::assertSame([], array_values(array_intersect(SeriesSplitCalendars::instances($old), SeriesSplitCalendars::instances($new))));
	}

	/** @return void Explicit equivalent dates must preserve PERIOD duration and EXDATE parameters in the stored readback, not merely their nominal identities. */
	public function testExplicitEquivalentDatesPreserveTheImportedPeriodAndExclusionNodes(): void {
		$this->recurrenceGrants = ['edit', 'create', 'recurrence', 'series.split'];
		$source = SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260301T000000Z\nDTSTART:20260316T090000Z\nDTEND:20260316T100000Z\n"
			. "RRULE:FREQ=WEEKLY;COUNT=6\nRDATE;VALUE=PERIOD:20260401T090000Z/PT2H\n"
			. "EXDATE;TZID=Europe/Berlin;X-KEEP=imported:20260406T110000\nSUMMARY:Imported durations");
		$this->store->addObject(1, 'split.ics', $source);
		$original = SeriesSplitCalendars::read($source); $master = SeriesSplitCalendars::master($original);
		$period = $master->RDATE->serialize(); $excluded = $master->EXDATE->serialize();
		$prepared = $this->writeHandlers['calendar_update_event']->prepare(['calendar' => self::PERSONAL, 'uid' => 'split',
			'splitFrom' => '2026-03-30T09:00:00Z', 'recurrence' => ['frequency' => 'WEEKLY', 'count' => 4,
				'dates' => ['2026-04-01T09:00:00Z'], 'exceptDates' => ['2026-04-06T09:00:00Z']]], 'alice');
		$context = $prepared->split; $item = self::json($prepared->dispatch()); self::assertSame('applied', $item['splitReceipt']['status']);
		$new = SeriesSplitCalendars::read($this->store->objects[1][$context->uri]['data']);
		$old = SeriesSplitCalendars::read($this->store->objects[1]['split.ics']['data']);
		$observed = SeriesSplitCalendars::master($new);
		self::assertSame($period, $observed->RDATE->serialize(), 'The two-hour PERIOD must not become a one-hour master-duration occurrence');
		self::assertSame($excluded, $observed->EXDATE->serialize(), 'An explicitly equivalent exclusion retains its own TZID and extension parameter');
		$left = SeriesSplitCalendars::instances($old); $right = SeriesSplitCalendars::instances($new);
		self::assertSame([], array_values(array_intersect($left, $right)));
		$all = [...$left, ...$right]; sort($all); self::assertSame(SeriesSplitCalendars::instances($original), $all);
		self::assertSame($period, SeriesSplitCalendars::master($context->migratedSeries)->RDATE->serialize());
	}
}
