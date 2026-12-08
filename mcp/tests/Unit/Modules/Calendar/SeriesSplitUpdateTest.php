<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Approval\SharedGuard;
use OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver;
use OCA\Mcp\Modules\Calendar\Locating\{EventRepository, ScopedCalendarAccess};
use OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The existing update tool routes a split before its single-occurrence branch and prepares again on confirmation. */
final class SeriesSplitUpdateTest extends CalendarTestCase {
	/** @return void Explicit split authority and a complete imported series, independent of a schema publication. */
	protected function setUp(): void {
		parent::setUp(); Translator::reset();
		$this->recurrenceGrants = ['edit', 'create', 'recurrence', 'series.split'];
		$this->store->addObject(1, 'split.ics', SeriesSplitCalendars::weekly());
	}

	/** @param array<string, mixed> $extra Extra split inputs. @return array<string, mixed> A cut plus a new-series text change, never a whole-series edit. */
	private function arguments(array $extra = []): array {
		return $extra + ['calendar' => self::PERSONAL, 'uid' => 'split', 'splitFrom' => SeriesSplitCalendars::CUT, 'summary' => 'New title'];
	}

	/** @return void Merely adding splitFrom can never silently rename the whole original series. */
	public function testExistingUpdatePreviewShowsBothSeriesWithoutWriting(): void {
		$plan = $this->approval->preview('calendar_update_event', $this->writeHandlers['calendar_update_event'], $this->arguments(), 'alice');
		self::assertSame('split', $plan['split']['oldSeries']['uid']);
		self::assertSame('New title', $plan['split']['newSeries']['summary']);
		self::assertFalse($plan['split']['newSeries']['uidReserved']);
		self::assertSame(SeriesSplitCalendars::weekly(), $this->store->objects[1]['split.ics']['data']);
		$this->assertNoWrites();
	}

	/** @return void Confirmation uses its own freshly prepared UID and forecasts; the preview UID is never reserved or reused. */
	public function testConfirmationWritesItsFreshPreparationAndPreservesTheOldTitle(): void {
		$draft = $this->writeHandlers['calendar_update_event'];
		$plan = $this->approval->preview('calendar_update_event', $draft, $this->arguments(), 'alice');
		$item = self::json($this->approval->execute($draft, $this->arguments(['confirm' => true]), 'alice'));
		self::assertSame('applied', $item['splitReceipt']['status']);
		$uid = $item['splitReceipt']['newSeries']['uid'];
		self::assertNotSame($plan['split']['newSeries']['uid'], $uid);
		self::assertArrayNotHasKey($plan['split']['newSeries']['uri'], $this->store->objects[1]);
		self::assertArrayHasKey($uid . '.ics', $this->store->objects[1]);
		self::assertSame('Weekly', (string)SeriesSplitCalendars::master(SeriesSplitCalendars::read($this->store->objects[1]['split.ics']['data']))->SUMMARY);
		self::assertSame('New title', (string)SeriesSplitCalendars::master(SeriesSplitCalendars::read($this->store->objects[1][$uid . '.ics']['data']))->SUMMARY);
		self::assertSame(['put', 'update'], array_column($this->dav->calls, 0));
	}

	/** @return iterable<string, array{string}> Every split prerequisite is checked before the whole-series text route. */
	public static function grants(): iterable { foreach (['edit', 'create', 'recurrence', 'series.split'] as $grant) { yield $grant => [$grant]; } }

	/** @param string $grant Revoked authority. @return void Presence of splitFrom always reaches the stricter branch. */
	#[DataProvider('grants')]
	public function testMissingSplitGrantCannotFallThroughToTheWholeSeriesRoute(string $grant): void {
		$this->recurrenceGrants = array_values(array_diff($this->recurrenceGrants, [$grant]));
		$this->expectException(CalendarException::class);
		try { $this->writeHandlers['calendar_update_event']->prepare($this->arguments(), 'alice'); }
		finally { $this->assertNoWrites(); }
	}

	/** @return void Conflicting occurrence selectors must be rejected by split policy, not accepted by the occurrence branch. */
	public function testOccurrenceSelectorCannotHideASplit(): void {
		$this->expectException(CalendarArgumentException::class);
		$this->expectExceptionMessage('splitFrom cannot be combined with recurrenceId or participationStatus.');
		$this->writeHandlers['calendar_update_event']->prepare($this->arguments(['recurrenceId' => SeriesSplitCalendars::CUT]), 'alice');
	}
	/** @return iterable<string, array{string}> Invalid syntax must have the same result regardless of UID existence. */
	public static function invalidSelectors(): iterable { yield 'existing' => ['split']; yield 'missing' => ['absent']; }

	/** @param string $uid Series identity. @return void The complete split draft rejects syntax before native calendar or event I/O. */
	#[DataProvider('invalidSelectors')]
	public function testMalformedSplitHasNoCalendarOrObjectIo(string $uid): void {
		$access = $this->createMock(ScopedCalendarAccess::class); $access->expects(self::never())->method('resolveWritable');
		$events = $this->createMock(EventRepository::class); $events->expects(self::never())->method('forChange');
		$events->expects(self::never())->method('policySnapshot');
		$grants = $this->createMock(GrantPolicy::class); $grants->method('granted')->willReturn(true);
		$draft = SeriesSplitDoubles::draft($this, $access, new SharedGuard($this->users()), $this->dav, $this->store, $events,
			new AttendeeResolver($this->users()), $this->createMock(ITimeFactory::class), $grants, $this->createMock(RecurrenceCapacity::class));
		$this->expectException(CalendarArgumentException::class);
		try { $draft->prepare(['calendar' => self::PERSONAL, 'uid' => $uid, 'splitFrom' => '2026-03-30T09:00:00'], 'alice'); }
		finally { $this->assertNoWrites(); }
	}

}
