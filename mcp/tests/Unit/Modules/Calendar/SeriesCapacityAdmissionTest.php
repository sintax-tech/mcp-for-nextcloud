<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Both public write phases consult native capacity, including revalidation after a successful preview. */
final class SeriesCapacityAdmissionTest extends CalendarTestCase {
	/** @return void English source reasons are asserted independently of the shared fixture's translated locale. */
	protected function setUp(): void {
		parent::setUp();
		\OCA\Mcp\L10n\Translator::reset();
	}

	/** @return iterable<string, array{string}> The existing public tools; no new recurrence tool. */
	public static function tools(): iterable {
		yield 'create' => ['calendar_create_event'];
		yield 'update' => ['calendar_update_event'];
	}

	/** @param string $tool Existing public write. @return void A native overflow is refused in the plan, with no dispatch. */
	#[DataProvider('tools')]
	public function testRefusesBeforePlanAndEffect(string $tool): void {
		$args = $this->arguments($tool);
		$reader = PinnedRecurrenceIndex::reader('34');
		$this->capacity($tool, static fn (string $data): array => $reader->getDenormalizedData($data));
		try {
			$this->module->preview($tool, $args, 'alice');
			self::fail('A plan promised a series the native PUT would refuse');
		} catch (CalendarException $refusal) { self::assertSame(RecurrenceCapacityTest::LIMIT, $refusal->getMessage()); }
		self::assertToolError($this->call($tool, $args), RecurrenceCapacityTest::LIMIT);
		$this->assertNoWrites();
	}

	/** @param string $tool Existing public write. @return void The effect reads native capacity again rather than trusting the prior plan. */
	#[DataProvider('tools')]
	public function testCapacityIsRevalidatedAfterPreview(string $tool): void {
		$args = $this->arguments($tool);
		$available = true; $calls = 0;
		$this->capacity($tool, static function () use (&$available, &$calls): array {
			++$calls;
			if (!$available) { throw new \RuntimeException('native read unavailable'); }
			return [];
		});
		$plan = $this->module->preview($tool, $args, 'alice');
		self::assertTrue($plan['requiresConfirmation']);
		$available = false;
		self::assertToolError($this->call($tool, $args), RecurrenceCapacityTest::UNAVAILABLE);
		self::assertSame(2, $calls);
		$this->assertNoWrites();
	}

	/** @param string $tool Tool under test. @return array<string, mixed> Same finite series on the create/update paths. */
	private function arguments(string $tool): array {
		$this->calendarGrants = ['read', 'create', 'edit', 'delete'];
		$args = ['calendar' => self::PERSONAL, 'recurrence' => ['frequency' => 'DAILY', 'count' => 3500]];
		if ($tool === 'calendar_create_event') {
			return $args + ['summary' => 'Capacity', 'start' => '2026-01-01', 'end' => '2026-01-02', 'allDay' => true];
		}
		$this->store->addObject(1, 'capacity.ics', RecurrenceCapacityCases::calendar('RRULE:FREQ=DAILY;COUNT=3'));
		return $args + ['uid' => 'capacity'];
	}

	/** @param string $tool Existing draft. @param \Closure(string): array<string, mixed> $read Request-local native reader. @return void Installs only the read port; DAV effect double is unchanged. */
	private function capacity(string $tool, \Closure $read): void {
		$draft = $this->writeHandlers[$tool];
		(new \ReflectionProperty($draft, 'capacity'))->setValue($draft, RecurrenceCapacityDoubles::adapter($read));
	}
}
