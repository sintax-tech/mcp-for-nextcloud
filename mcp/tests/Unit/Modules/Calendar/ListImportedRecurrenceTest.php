<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestCase;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use PHPUnit\Framework\Attributes\DataProvider;

/** Imported mixed recurrence is explicit in the published list without changing ordinary or redacted output. */
final class ListImportedRecurrenceTest extends CalendarTestCase {
	/** @return iterable<string, array{string, string}> Each supported language explains that the rule is ignored. */
	public static function languages(): iterable {
		yield 'English' => ['en', 'Nextcloud uses the start and the extra dates only, ignoring the rule'];
		yield 'Portuguese' => ['pt_BR', 'O Nextcloud usa somente o início e as datas adicionais e ignora a regra'];
		yield 'Spanish' => ['es', 'Nextcloud usa solo el inicio y las fechas adicionales e ignora la regla'];
		yield 'German' => ['de', 'Nextcloud verwendet nur den Beginn und die zusätzlichen Termine und ignoriert die Regel'];
	}

	/**
	 * @param string $language Account language.
	 * @param string $meaning Expected explanation in that language.
	 * @return void The guide publishes the marker and its native limitation without falling back to untranslated English.
	 */
	#[DataProvider('languages')]
	public function testGuideExplainsTheNativeLimitationInEveryLanguage(string $language, string $meaning): void {
		Translator::use(new JsonL10n($language));
		try {
			$guide = $this->registry->call('mcp_guide', ['tool' => 'calendar_list_events'], 'alice');
			$notes = array_values(array_filter($guide['structuredContent']['notes'], static fn (string $note): bool => str_contains($note, 'recurrenceSource RRULE+RDATE')));
			self::assertCount(1, $notes);
			self::assertStringContainsString($meaning, $notes[0]);
		} finally {
			Translator::reset();
		}
	}

	/** @return iterable<string, array{string, bool, int}> Stored recurrence, expected marker and effective count. */
	public static function sources(): iterable {
		yield 'single event' => ['', false, 1];
		yield 'rule only' => ["RRULE:FREQ=DAILY;COUNT=3", false, 3];
		yield 'dates only' => ["RDATE:20260312T100000Z", false, 2];
		yield 'mixed import' => ["RRULE:FREQ=DAILY;COUNT=3\nRDATE:20260312T100000Z", true, 2];
	}

	/**
	 * @param string $source Imported recurrence properties.
	 * @param bool $mixed Whether the explicit marker is expected.
	 * @param int $count Independently expected native occurrence count.
	 * @return void Ordinary items omit the field; every mixed-series instance declares its source.
	 */
	#[DataProvider('sources')]
	public function testSourceIsDeclaredOnlyForMixedImports(string $source, bool $mixed, int $count): void {
		$this->store->addObject(1, 'mixed.ics', self::ics("UID:mixed\nSUMMARY:Imported\n"
			. "DTSTART:20260310T100000Z\nDTEND:20260310T110000Z\n" . $source));
		$items = $this->items(self::PERSONAL);
		self::assertCount($count, $items);
		foreach ($items as $item) {
			if ($mixed) { self::assertSame('RRULE+RDATE', $item['recurrenceSource']); }
			else { self::assertArrayNotHasKey('recurrenceSource', $item); }
		}
		if ($mixed) { self::assertSame(['2026-03-10T10:00:00.000Z', '2026-03-12T10:00:00.000Z'], array_column($items, 'start')); }
	}

	/** @return void An override remains identified as part of the mixed series even though its own properties have no rule or dates. */
	public function testOverrideKeepsItsMastersSourceIndicator(): void {
		$override = "BEGIN:VEVENT\nUID:mixed\nRECURRENCE-ID:20260312T100000Z\n"
			. "DTSTART:20260312T150000Z\nDTEND:20260312T160000Z\nEND:VEVENT";
		$this->store->addObject(1, 'mixed.ics', self::ics("UID:mixed\nDTSTART:20260310T100000Z\nDTEND:20260310T110000Z\n"
			. "RRULE:FREQ=DAILY;COUNT=3\nRDATE:20260312T100000Z", $override));
		$items = $this->items(self::PERSONAL);
		self::assertSame(['2026-03-10T10:00:00.000Z', '2026-03-12T15:00:00.000Z'], array_column($items, 'start'));
		self::assertSame(['RRULE+RDATE', 'RRULE+RDATE'], array_column($items, 'recurrenceSource'));
	}

	/** @return void Neither confidential nor private imported series reveal their recurrence structure to another owner. */
	public function testHiddenAndBusySeriesDoNotExposeTheIndicator(): void {
		foreach (['PRIVATE', 'CONFIDENTIAL'] as $class) {
			$this->store->addObject(3, $class . '.ics', self::ics("UID:$class\nCLASS:$class\nSUMMARY:Secret\n"
				. "DTSTART:20260310T100000Z\nDTEND:20260310T110000Z\nRRULE:FREQ=DAILY;COUNT=3\nRDATE:20260312T100000Z"));
		}
		$items = $this->items(self::TEAM);
		self::assertCount(2, $items);
		foreach ($items as $item) {
			self::assertSame('CONFIDENTIAL', $item['uid']);
			self::assertSame('Ocupado', $item['summary']);
			self::assertArrayNotHasKey('recurrenceSource', $item);
		}
	}

	/** @param string $calendar Visible calendar path. @return list<array<string, mixed>> Published occurrence items. */
	private function items(string $calendar): array {
		return self::json($this->call('calendar_list_events', ['calendar' => $calendar, 'from' => '2026-03-10', 'to' => '2026-03-14']));
	}

	/** @return void A visible override does not disclose recurrence properties belonging to its private master. */
	public function testPublicOverrideDoesNotRevealItsPrivateMastersRecurrence(): void {
		$override = "BEGIN:VEVENT\nUID:mixed\nCLASS:PUBLIC\nRECURRENCE-ID:20260312T100000Z\n"
			. "DTSTART:20260312T150000Z\nDTEND:20260312T160000Z\nEND:VEVENT";
		$this->store->addObject(3, 'mixed.ics', self::ics("UID:mixed\nCLASS:PRIVATE\n"
			. "DTSTART:20260310T100000Z\nDTEND:20260310T110000Z\nRRULE:FREQ=DAILY;COUNT=3\nRDATE:20260312T100000Z", $override));
		$items = $this->items(self::TEAM);
		self::assertCount(1, $items);
		self::assertSame('2026-03-12T15:00:00.000Z', $items[0]['start']);
		self::assertArrayNotHasKey('recurrenceSource', $items[0]);
	}
}
