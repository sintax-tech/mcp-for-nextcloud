<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarAccess, ScopedCalendarAccess, SubscriptionAccess};
use OCA\Mcp\Modules\Calendar\Reading\ListCalendarsHandler;
use OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions;
use OCA\Mcp\Tests\Unit\Tools\Calendar\{FakeCalendarStore, ScopeStub};
use PHPUnit\Framework\TestCase;

/** A subscription feed URL may be its credential (#93): calendar_list_calendars never returns any piece of it. */
final class SubscriptionFeedUrlTest extends TestCase {
	/** The store drops the feed URL at the native boundary, although the native row carries it. */
	public function testStoreRowsNeverCarryTheFeedUrl(): void {
		$rows = TokenFeedFixture::store($this, 7, 'token-feed', '')->subscriptionsForPrincipal('principals/users/alice');
		self::assertCount(1, $rows);
		self::assertSame(['id', 'uri', 'displayName', 'lastUpdated'], array_keys($rows[0]));
		self::assertArrayNotHasKey('source', $rows[0]);
		TokenFeedFixture::assertNoLeak(print_r($rows, true));
	}

	/** The listing keeps the subscription fields, and neither the result nor the calendars behind it hold the URL. */
	public function testCalendarListingNeverReturnsTheFeedUrl(): void {
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('granted')->willReturn(true);
		$scope = new ScopeStub();
		$access = new ScopedCalendarAccess(new CalendarAccess(new FakeCalendarStore()), $scope,
			new SubscriptionAccess(TokenFeedFixture::store($this, 7, 'token-feed', ''), $grants, $scope), exclusions: new NoCollectionExclusions());
		$result = (new ListCalendarsHandler($access))->handle('alice', []);
		$row = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)[0];
		self::assertSame(['subscription' => true, 'readOnly' => true, 'provenance' => 'untrusted-third-party-cache', 'lastUpdated' => null],
			array_intersect_key($row, array_flip(['subscription', 'readOnly', 'provenance', 'lastUpdated'])));
		self::assertArrayNotHasKey('source', $row);
		TokenFeedFixture::assertNoLeak(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		TokenFeedFixture::assertNoLeak(print_r($access->visible('alice'), true));
	}
}
