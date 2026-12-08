<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarStore, Classification, EventRepository};
use OCA\Mcp\Platform\Dav\Calendar;
use PHPUnit\Framework\TestCase;

/** Required policy precedes UID lookup and ETag admission, including whole-series mutations that would carry protected RIDs. */
final class EventRepositoryExclusionsTest extends TestCase {
	/** @return void A personal scheduling UID denies only its actor before even looking up content or an ETag. */
	public function testSeriesDenialPrecedesNativeLookupAndEtag(): void {
		$store = $this->createMock(CalendarStore::class);
		$store->expects(self::never())->method('objectByUid');
		$raw = $this->raw(EventExclusionIdentity::personal('alice', 'uid'));
		$repository = new EventRepository($store, new Classification(), EventRuleDoubles::fromRaw($this, static fn () => $raw));
		$this->expectException(CalendarException::class);
		$repository->forChange($this->calendar(), 'uid', 'alice', 'stale-etag');
	}

	/** @return void Corrupt policy closes an empty/missing lookup too; it never becomes a permissive empty set. */
	public function testUnreadablePolicyFailsBeforeMissingLookup(): void {
		$store = $this->createMock(CalendarStore::class);
		$store->expects(self::never())->method('objectByUid');
		$repository = new EventRepository($store, new Classification(), EventRuleDoubles::fromRaw($this, static fn () => '{"v":999}'));
		$this->expectException(PolicyUnavailable::class);
		$repository->forChange($this->calendar(), 'missing', 'alice', null);
	}

	/** @return void Other participants keep their own event access; native ETag conflicts still apply unchanged. */
	public function testAnotherActorRetainsAccessAndOriginalEtagChecks(): void {
		$store = $this->createMock(CalendarStore::class);
		$row = ['id' => 7, 'uri' => 'event.ics', 'etag' => 'current', 'deleted' => false,
			'data' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\nDTSTART:20261201T100000Z\r\nORGANIZER:mailto:owner@example.test\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"];
		$store->expects(self::exactly(2))->method('objectByUid')->with(1, 'uid', 'VEVENT')->willReturn($row);
		$raw = $this->raw(EventExclusionIdentity::personal('alice', 'uid'));
		$repository = new EventRepository($store, new Classification(), EventRuleDoubles::fromRaw($this, static fn () => $raw));
		self::assertSame('event.ics', $repository->forChange($this->calendar('bob'), 'uid', 'bob', 'current')->uri);
		$this->expectException(CalendarException::class);
		$repository->forChange($this->calendar('bob'), 'uid', 'bob', 'stale');
	}

	/** @return void A whole-series update/delete/move cannot transport a protected occurrence to a new path/owner/UID. */
	public function testWholeSeriesMutationRefusesApplicableOccurrenceProtection(): void {
		$store = $this->createMock(CalendarStore::class);
		$store->expects(self::never())->method('objectByUid');
		$identity = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'uid'), OccurrenceRecurrenceId::date('20261201'));
		$raw = $this->raw($identity);
		$repository = new EventRepository($store, new Classification(), EventRuleDoubles::fromRaw($this, static fn () => $raw));
		$this->expectException(CalendarException::class);
		$repository->forChange($this->calendar(), 'uid', 'alice', null);
	}

	/** @param \OCA\Mcp\Access\Excluding\Events\EventRuleIdentity $identity Strict series/occurrence policy.
	 * @return string Complete policy on the same native UID.
	 */
	private function raw(\OCA\Mcp\Access\Excluding\Events\EventRuleIdentity $identity): string {
		return (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
	}

	/** @param string $owner Native calendar owner, independent of the operation actor. @return Calendar Already resolved native collection. */
	private function calendar(string $owner = 'alice'): Calendar {
		return new Calendar(1, 'personal', 'Personal', $owner, 'principals/users/' . $owner, true, '/remote.php/dav/calendars/' . $owner . '/personal/');
	}
}
