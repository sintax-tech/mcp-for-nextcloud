<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Excluding\{CollectionExclusions, CollectionIdentity};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarAccess, ScopedCalendarAccess, SubscriptionAccess, SubscriptionStore};
use OCA\Mcp\Tests\Unit\Tools\Calendar\{FakeCalendarStore, ScopeStub};
use PHPUnit\Framework\TestCase;

/** Collection denial precedes content, applies to tasks and events, and cannot cross a subscription ID boundary. */
final class CalendarCollectionExclusionTest extends TestCase {
	/** @return void A shared numeric ID never aliases a regular collection and a feed. */
	public function testRegularRuleCoversBothComponentsWithoutHidingSameIdFeed(): void {
		$denied = ['calendar.collection:7'];
		$access = $this->access($denied);
		self::assertSame(['feed'], array_map(static fn ($calendar) => $calendar->uri, $access->visible('alice')));
		self::assertSame([], $access->visible('alice', 'VTODO'));
		self::assertTrue($access->resolve('alice', '/remote.php/dav/calendars/alice/feed/')->subscription);
		foreach (['VEVENT', 'VTODO'] as $component) {
			try { $access->resolve('alice', '/remote.php/dav/calendars/alice/regular/', $component); self::fail('Excluded regular collection resolved'); }
			catch (CalendarException $failure) { self::assertSame(CalendarException::notFound()->getMessage(), $failure->getMessage()); }
		}
	}

	/** @return void Confirm-time admission uses current rules, not the collection authorized at preview. */
	public function testRevocationIsSeenOnTheSameAccessInstance(): void {
		$denied = [];
		$access = $this->access($denied);
		self::assertSame(7, $access->resolveWritable('alice', '/remote.php/dav/calendars/alice/regular/')->id);
		$denied = ['calendar.collection:7', 'calendar.subscription:7'];
		self::assertSame([], $access->visible('alice'));
		foreach (['regular', 'feed'] as $uri) {
			try { $access->resolveWritable('alice', '/remote.php/dav/calendars/alice/' . $uri . '/'); self::fail('Revoked collection remained writable'); }
			catch (CalendarException $failure) { self::assertSame(CalendarException::notFound()->getMessage(), $failure->getMessage()); }
		}
	}

	/** @return void Unavailable exclusion policy never falls back to native visibility. */
	public function testPolicyFailureCannotExposeCollection(): void {
		$denied = [];
		$policy = $this->createMock(CollectionExclusions::class);
		$policy->method('excludes')->willThrowException(new PolicyUnavailable());
		$this->expectException(PolicyUnavailable::class);
		$this->access($denied, $policy)->visible('alice');
	}

	/** @return void A calendar page reads the complete configuration once for every native collection. */
	public function testCalendarPageReadsPolicyOnce(): void {
		$config = $this->createMock(\OCP\IAppConfig::class);
		$config->expects(self::once())->method('clearCache')->with(false);
		$config->expects(self::once())->method('getValueString')->willReturn('{"v":1,"rules":[]}');
		$regular = new FakeCalendarStore();
		foreach (range(1, 40) as $id) { $regular->addCalendar('principals/users/alice', $id, 'calendar-' . $id, 'principals/users/alice'); }
		$access = new ScopedCalendarAccess(new CalendarAccess($regular), new ScopeStub(), null, new \OCA\Mcp\Access\Excluding\CollectionExclusionStore($config));
		self::assertCount(40, $access->visible('alice'));
	}

	/** @param list<string> $denied Mutable typed keys. @param CollectionExclusions|null $policy Failure injection.
	 * @return ScopedCalendarAccess Existing scope and subscription admission, composed with exclusion policy.
	 */
	private function access(array &$denied, ?CollectionExclusions $policy = null): ScopedCalendarAccess {
		$regular = new FakeCalendarStore();
		$regular->addCalendar('principals/users/alice', 7, 'regular', 'principals/users/bob');
		$feeds = $this->createMock(SubscriptionStore::class);
		$feeds->method('subscriptionsForPrincipal')->willReturn([
			['id' => 7, 'uri' => 'feed', 'displayName' => 'External', 'source' => null, 'lastUpdated' => null],
		]);
		$grants = $this->createMock(GrantPolicy::class); $grants->method('granted')->willReturn(true);
		$scope = new ScopeStub();
		if ($policy === null) {
			$policy = $this->createMock(CollectionExclusions::class);
			$policy->method('excludes')->willReturnCallback(static function (CollectionIdentity $identity) use (&$denied): bool {
				return in_array($identity->key(), $denied, true);
			});
		}
		return new ScopedCalendarAccess(new CalendarAccess($regular), $scope, new SubscriptionAccess($feeds, $grants, $scope), exclusions: $policy);
	}
}
