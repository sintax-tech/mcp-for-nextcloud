<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Modules\Calendar\CalendarEventReference;
use OCA\Mcp\Modules\Calendar\Locating\{Classification, EventExpander, EventRepository};
use OCA\Mcp\Modules\Calendar\Scheduling\CollisionCheck;
use OCA\Mcp\Tests\Unit\Tools\Calendar\{FakeCalendarStore, ScopeStub};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** One explicit complete snapshot survives reference batches and draft collision checks without repeated config reads. */
final class CalendarSnapshotReuseTest extends TestCase {
	/** @return void A caller-supplied batch snapshot prevents config/cache reads for every reference item. */
	public function testRepeatedReferencesUseTheSuppliedSnapshot(): void {
		$reads = 0; [$store, $repo] = $this->scene($reads);
		$reference = new CalendarEventReference(ScopeStub::access($store), $store, $repo, new Classification());
		$snapshot = $reference->snapshot(); $initial = $reads; self::assertGreaterThan(0, $initial);
		for ($i = 0; $i < 50; ++$i) self::assertNotNull($reference->read('alice', '/remote.php/dav/calendars/alice/personal/', 'uid', $snapshot)->item);
		self::assertSame($initial, $reads);
	}

	/** @return void Change admission passes its snapshot through the stored event to collisions; later operations still reread. */
	public function testDraftAndCollisionReuseOneSnapshot(): void {
		$reads = 0; [$store, $repo] = $this->scene($reads);
		$calendar = ScopeStub::access($store)->resolve('alice', '/remote.php/dav/calendars/alice/personal/');
		$stored = $repo->forChange($calendar, 'uid', 'alice', null); $initial = $reads;
		self::assertNotNull($stored->policy);
		$check = new CollisionCheck($store, $repo, new Classification(), new EventExpander(), new NullLogger());
		$check->find($calendar, 'alice', new DateTimeImmutable('2026-12-01T09:00:00Z'), new DateTimeImmutable('2026-12-01T10:00:00Z'), false, policy: $stored->policy);
		self::assertSame($initial, $reads);
		$repo->forChange($calendar, 'uid', 'alice', null); self::assertGreaterThan($initial, $reads);
	}

	/** @param int $reads Config access count, not native item count. @return array{FakeCalendarStore,EventRepository} Real parser/policy over native storage double. */
	private function scene(int &$reads): array {
		$store = new FakeCalendarStore(); $store->addCalendar('principals/users/alice', 1, 'personal', 'principals/users/alice');
		$store->addObject(1, 'event.ics', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\nDTSTART:20261201T090000Z\r\nDTEND:20261201T100000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$policy = EventRuleDoubles::fromRaw($this, static function () use (&$reads): ?string { ++$reads; return null; });
		return [$store, new EventRepository($store, new Classification(), $policy)];
	}
}
