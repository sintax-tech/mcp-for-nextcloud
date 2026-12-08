<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleIdentity, EventRuleRegistry, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarStore, Classification, EventRepository};
use OCA\Mcp\Modules\Calendar\Moving\EventRelocator;
use OCA\Mcp\Modules\Calendar\Writing\CalendarDav;
use OCA\Mcp\Tests\Unit\Tools\Calendar\{FakeCalendarStore, ScopeStub};
use PHPUnit\Framework\TestCase;

/** A transfer must not introduce a protected UID/RID under another owner, even when the source itself is unprotected. */
final class EventTransferExclusionsTest extends TestCase {
	/** @return void Destination common series/occurrence policy denies before any source UID/ETag lookup or MOVE. */
	public function testDestinationProtectionPrecedesAllContentAndMoveEffects(): void {
		foreach ([EventExclusionIdentity::administrative('common', 'uid', 'bob'), new OccurrenceExclusionIdentity(
			EventExclusionIdentity::administrative('common', 'uid', 'bob'), OccurrenceRecurrenceId::date('20261201'))] as $identity) {
			$store = $this->createMock(CalendarStore::class); $store->expects(self::never())->method('objectByUid');
			$dav = $this->createMock(CalendarDav::class); $dav->expects(self::never())->method('move');
			$reads = 0;
			$relocator = $this->relocator($identity, $store, $dav, $reads);
			try { $relocator->prepare('alice', '/remote.php/dav/calendars/alice/personal/', 'uid', '/remote.php/dav/calendars/alice/shared/', 'stale', true); self::fail('Protected destination admitted'); }
			catch (CalendarException) { self::assertSame(2, $reads, 'One presence-aware complete policy read for both sides'); }
		}
	}

	/** @return void A common rule for a different owner does not deny either side; the ordinary source lookup still occurs. */
	public function testUnrelatedOwnerRulePreservesNativeSourceLookup(): void {
		$store = $this->createMock(CalendarStore::class); $store->expects(self::once())->method('objectByUid')->with(1, 'uid', 'VEVENT')->willReturn(null);
		$dav = $this->createMock(CalendarDav::class); $dav->expects(self::never())->method('move');
		$reads = 0;
		$relocator = $this->relocator(EventExclusionIdentity::administrative('common', 'uid', 'carol'), $store, $dav, $reads);
		try { $relocator->prepare('alice', '/remote.php/dav/calendars/alice/personal/', 'uid', '/remote.php/dav/calendars/alice/shared/', 'stale', true); self::fail('Missing native source accepted'); }
		catch (CalendarException) { self::assertSame(2, $reads); }
	}

	/** @return void Source personal policy remains mandatory before native source/target collision reads. */
	public function testSourceRuleAlsoDeniesBeforeAnyNativeLookup(): void {
		$store = $this->createMock(CalendarStore::class); $store->expects(self::never())->method('objectByUid');
		$dav = $this->createMock(CalendarDav::class); $dav->expects(self::never())->method('move');
		$reads = 0; $relocator = $this->relocator(EventExclusionIdentity::personal('alice', 'uid'), $store, $dav, $reads);
		$this->expectException(CalendarException::class);
		$relocator->prepare('alice', '/remote.php/dav/calendars/alice/personal/', 'uid', '/remote.php/dav/calendars/alice/shared/', null, true);
	}

	/** @param EventRuleIdentity $identity Complete policy. @param CalendarStore $store Native content boundary. @param CalendarDav $dav Native effects.
	 * @param int $reads Raw config accesses, including hasKey. @return EventRelocator Real move/transfer preparation with native metadata.
	 */
	private function relocator(EventRuleIdentity $identity, CalendarStore $store, CalendarDav $dav, int &$reads): EventRelocator {
		$metadata = new FakeCalendarStore();
		$metadata->addCalendar('principals/users/alice', 1, 'personal', 'principals/users/alice');
		$metadata->addCalendar('principals/users/alice', 2, 'shared', 'principals/users/bob');
		$raw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
		$policy = EventRuleDoubles::fromRaw($this, static function () use ($raw, &$reads): string { $reads++; return $raw; });
		return new EventRelocator(ScopeStub::access($metadata), $store, $dav, new EventRepository($store, new Classification(), $policy));
	}
}
