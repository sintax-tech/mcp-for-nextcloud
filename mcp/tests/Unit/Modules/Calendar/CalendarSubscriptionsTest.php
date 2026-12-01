<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Locating\SubscriptionAccess;
use OCA\Mcp\Modules\Calendar\Locating\SubscriptionStore;
use OCA\Mcp\Tests\Unit\Tools\Calendar\ScopeStub;
use PHPUnit\Framework\TestCase;

/** Proves subscriptions require their own grant and cannot inherit regular calendar scope. */
final class CalendarSubscriptionsTest extends TestCase {
	/** A denied grant must not even enumerate third-party feeds. */
	public function testDeniedGrantDoesNotReadSubscriptions(): void {
		$store = $this->createMock(SubscriptionStore::class);
		$store->expects(self::never())->method('subscriptionsForPrincipal');
		$grants = $this->createMock(GrantPolicy::class);
		$grants->expects(self::once())->method('granted')->with('alice', 'calendar', 'subscriptions')->willReturn(false);
		self::assertSame([], (new SubscriptionAccess($store, $grants, new ScopeStub()))->visible('alice'));
	}

	/** Native subscription identity is distinct even when both tables allocated the same number. */
	public function testGrantedFeedIsReadOnlyAndDoesNotCollideWithCalendarId(): void {
		$store = $this->createMock(SubscriptionStore::class);
		$store->expects(self::once())->method('subscriptionsForPrincipal')->with('principals/users/alice')->willReturn([
			['id' => 7, 'uri' => 'holidays', 'displayName' => 'Holidays', 'source' => 'https://example.invalid/feed.ics', 'lastUpdated' => null],
		]);
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('granted')->willReturn(true);
		$scope = new ScopeStub();
		$feeds = (new SubscriptionAccess($store, $grants, $scope))->visible('alice');
		self::assertCount(1, $feeds);
		self::assertFalse($feeds[0]->writable);
		self::assertTrue($feeds[0]->subscription);
		self::assertSame(7, $feeds[0]->id);
		self::assertSame('/remote.php/dav/calendars/alice/holidays/', $feeds[0]->path);
		self::assertSame([['alice', 'calendar', 'subscription:7']], $scope->asked);
	}

	/** Selecting regular calendar 7 never selects subscription 7 as a side effect. */
	public function testRegularCalendarScopeDoesNotAuthorizeFeed(): void {
		$store = $this->createMock(SubscriptionStore::class);
		$store->method('subscriptionsForPrincipal')->willReturn([
			['id' => 7, 'uri' => 'holidays', 'displayName' => 'Holidays', 'source' => null, 'lastUpdated' => null],
		]);
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('granted')->willReturn(true);
		$scope = (new ScopeStub())->restrict('calendar', ['7']);
		self::assertSame([], (new SubscriptionAccess($store, $grants, $scope))->visible('alice'));
	}
}
