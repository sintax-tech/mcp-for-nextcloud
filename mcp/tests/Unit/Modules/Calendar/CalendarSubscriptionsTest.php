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
	/** A persisted old numeric restriction keeps regular access but conceals a same-id feed and its existence. */
	public function testPersistedRegularScopeNeverGrantsSubscriptionWithSameId(): void {
		$fx = new \OCA\Mcp\Tests\Unit\Access\ResourceScope\ScopeFixture($this);
		$writer = $fx->writer(false, null, new \OCA\Mcp\Access\ResourceScope\ScopeActivation());
		$writer->setResourceScope($fx->revision(), 'root', 'alice', 'calendar', ['11']);
		$grants = $fx->policy($writer);
		$grants->setGrant('alice', 'calendar', 'subscriptions', true);
		$store = $this->createMock(SubscriptionStore::class);
		$store->method('subscriptionsForPrincipal')->willReturn([
			['id' => 11, 'uri' => 'feed', 'displayName' => 'Feed', 'source' => null, 'lastUpdated' => null],
		]);
		$access = new \OCA\Mcp\Modules\Calendar\Locating\ScopedCalendarAccess(
			new \OCA\Mcp\Modules\Calendar\Locating\CalendarAccess($fx->calendars), $grants, new SubscriptionAccess($store, $grants, $grants), exclusions: new \OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions());
		self::assertSame([11], array_map(static fn ($calendar) => $calendar->id, $access->visible('alice')));
		try {
			$access->resolve('alice', '/remote.php/dav/calendars/alice/feed/');
			self::fail('Restricted feed resolved');
		} catch (\OCA\Mcp\Modules\Calendar\Failures\CalendarException $e) {
			self::assertSame(\OCA\Mcp\Modules\Calendar\Failures\CalendarException::notFound()->getMessage(), $e->getMessage());
		}
		$writer->setResourceScope($fx->revision(), 'root', 'alice', 'calendar', null);
		self::assertTrue($access->resolve('alice', '/remote.php/dav/calendars/alice/feed/')->subscription);
	}

}
