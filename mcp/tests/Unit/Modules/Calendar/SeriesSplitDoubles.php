<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Approval\SharedGuard;
use OCA\Mcp\Modules\Calendar\Composing\{AttendeeResolver, DateInput, EventBuilder, NominalSet, SplitIdentities};
use OCA\Mcp\Modules\Calendar\Editing\{SeriesSplitChange, SeriesSplitDraft, SeriesSplitPolicy, SplitIndexCoverage};
use OCA\Mcp\Modules\Calendar\Locating\{CalendarStore, Classification, EventRepository, ScopedCalendarAccess, PolicySplitExclusionGate, SplitExclusionGate};
use OCA\Mcp\Modules\Calendar\Scheduling\InvitationForecast;
use OCA\Mcp\Modules\Calendar\Writing\{CalendarDav, IndexedRange, RecurrenceCapacity, SeriesSplitReadback, SeriesSplitReadmission, SeriesSplitWrite};
use OCA\Mcp\Platform\Dav\Session;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\{IUser, IUserSession};
use PHPUnit\Framework\TestCase;

/** Production split graph over explicit unit ports; never replaces the exclusion binding of an HTTP integration cell. */
final class SeriesSplitDoubles {
	/** Static unit construction only. */
	private function __construct() {}

	/** @param TestCase $test Owner of the doubles. @param ScopedCalendarAccess $access Fixture scope and ACL. @param SharedGuard $shared Shared confirmation. @param CalendarDav $dav Recorded pipeline. @param CalendarStore $store Stored readbacks. @param EventRepository $events Classification and ETag. @param AttendeeResolver $people Fixture accounts. @param ITimeFactory $time Fixed clock. @param GrantPolicy $grants Mutable fixture policy. @param RecurrenceCapacity $capacity Native reader double. @return SeriesSplitDraft The real prepare/effect graph, with an current fixture protection policy and no attendees forecast by default. */
	public static function draft(TestCase $test, ScopedCalendarAccess $access, SharedGuard $shared, CalendarDav $dav, CalendarStore $store,
		EventRepository $events, AttendeeResolver $people, ITimeFactory $time, GrantPolicy $grants, RecurrenceCapacity $capacity, ?\OCA\Mcp\Modules\Calendar\Composing\EventGuestChange $guestChanges = null): SeriesSplitDraft {
		$gate = new PolicySplitExclusionGate();
		$forecast = $test->getMockBuilder(InvitationForecast::class)->getMock();
		$forecast->method('messages')->willReturn([]);
		$range = $test->getMockBuilder(IndexedRange::class)->getMock();
		$range->method('range')->willReturn(['first' => PHP_INT_MIN, 'last' => PHP_INT_MAX]);
		return new SeriesSplitDraft($access, $shared, $events, new SeriesSplitPolicy($grants, $people), $gate, SeriesPartitionTest::partition(),
			new SeriesSplitChange(RecurrenceDoubles::seriesEdit($grants), new EventBuilder(), new DateInput(), $people, $guestChanges ?? \OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceDoubles::guests($test, $people)), new SplitIdentities(new NominalSet()),
			$capacity, new SplitIndexCoverage($range), $forecast, $time, self::writer($test, $access, $shared, $dav, $store, $events, $people, $grants, $capacity, $gate));
	}

	/** @param TestCase $test Owner of an Alice session double. @param ScopedCalendarAccess $access Fixture scope and ACL. @param SharedGuard $shared Shared confirmation. @param CalendarDav $dav Recorded pipeline. @param CalendarStore $store Stored readbacks. @param EventRepository $events Classification and ETag. @param AttendeeResolver $people Fixture accounts. @param GrantPolicy $grants Mutable fixture policy. @param RecurrenceCapacity $capacity Native reader double. @param SplitExclusionGate $gate The same snapshot reader as the preparation. @return SeriesSplitWrite The actual writer, readback and revalidation; nothing has run yet. */
	public static function writer(TestCase $test, ScopedCalendarAccess $access, SharedGuard $shared, CalendarDav $dav, CalendarStore $store,
		EventRepository $events, AttendeeResolver $people, GrantPolicy $grants, RecurrenceCapacity $capacity, SplitExclusionGate $gate): SeriesSplitWrite {
		$user = $test->getMockBuilder(IUser::class)->getMock(); $user->method('getUID')->willReturn('alice');
		$session = $test->getMockBuilder(IUserSession::class)->getMock(); $session->method('getUser')->willReturn($user);
		$range = $test->getMockBuilder(IndexedRange::class)->getMock();
		$range->method('range')->willReturn(['first' => PHP_INT_MIN, 'last' => PHP_INT_MAX]);
		$admission = new SeriesSplitReadmission(new Session($session), $access, $shared, $events, new SeriesSplitPolicy($grants, $people), $gate, $capacity, new SplitIndexCoverage($range));
		return new SeriesSplitWrite($dav, new SeriesSplitReadback($store, $events, new Classification(), $admission), $admission);
	}
}
