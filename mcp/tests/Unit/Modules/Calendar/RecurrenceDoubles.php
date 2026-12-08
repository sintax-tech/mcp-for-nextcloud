<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceInput;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceWriter;
use OCA\Mcp\Modules\Calendar\Composing\SeriesSample;
use OCA\Mcp\Modules\Calendar\Creation\RecurringSeries;
use OCA\Mcp\Modules\Calendar\Editing\SeriesEdit;
use OCA\Mcp\Modules\Calendar\Editing\StoredRepetition;
use OCA\Mcp\Modules\Calendar\Approval\SharedGuard;
use OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver;
use OCA\Mcp\Modules\Calendar\Editing\{OccurrenceDraft, OccurrenceEdit, OccurrencePolicy};
use OCA\Mcp\Modules\Calendar\Locating\{CalendarStore, EventRepository, OccurrenceLocator, ScopedCalendarAccess};
use OCA\Mcp\Modules\Calendar\Presentation\EventMapper;
use OCA\Mcp\Modules\Calendar\Scheduling\Scheduling;
use OCA\Mcp\Modules\Calendar\Writing\{CalendarDav, OccurrenceReceipt};
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * The real repetition of calendar_create_event and series change of calendar_update_event over a given policy, for the
 * tests that build the drafts by hand.
 * A policy mock left unconfigured answers false to every grant, which is the default of calendar.recurrence.
 */
final class RecurrenceDoubles {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/** @param \PHPUnit\Framework\TestCase $test Double owner. @param \OCP\IUserManager $users Fixture native accounts. @return \OCA\Mcp\Modules\Calendar\Presentation\GuestDisclosure Session-visible classification for effect fixtures. */
	public static function disclosure(\PHPUnit\Framework\TestCase $test, \OCP\IUserManager $users): \OCA\Mcp\Modules\Calendar\Presentation\GuestDisclosure {
		$search = $test->getMockBuilder(\OCP\Collaboration\Collaborators\ISearch::class)->getMock();
		$search->method('search')->willReturnCallback(static function (string $address) use ($users): array {
			$uid = explode('@', $address, 2)[0];
			$user = $users->get($uid);
			$rows = $user !== null && strcasecmp($user->getEMailAddress() ?? '', $address) === 0 ? [['value'=>['shareWith'=>$uid]]] : [];
			return [['exact'=>['users'=>$rows]], false];
		});
		return new \OCA\Mcp\Modules\Calendar\Presentation\GuestDisclosure($test->getMockBuilder(GrantPolicy::class)->disableOriginalConstructor()->getMock(), new \OCA\Mcp\Modules\Calendar\Composing\InvitableGuestAccounts($search, $users));
	}

	/** @param \PHPUnit\Framework\TestCase $test Double owner. @param AttendeeResolver $people Released account admission. @return \OCA\Mcp\Modules\Calendar\Composing\EventGuestChange Real guest composition over native test ports. */
	public static function guests(\PHPUnit\Framework\TestCase $test, AttendeeResolver $people): \OCA\Mcp\Modules\Calendar\Composing\EventGuestChange {
		$accounts = new \OCA\Mcp\Modules\Calendar\Composing\InvitableGuestAccounts($test->getMockBuilder(\OCP\Collaboration\Collaborators\ISearch::class)->getMock(), $test->getMockBuilder(\OCP\IUserManager::class)->getMock());
		$grants = $test->getMockBuilder(GrantPolicy::class)->disableOriginalConstructor()->getMock();
		return new \OCA\Mcp\Modules\Calendar\Composing\EventGuestChange($people, new \OCA\Mcp\Modules\Calendar\Composing\ExternalGuestAdmission($grants, $accounts, $test->getMockBuilder(\OCP\IAppConfig::class)->getMock()), new EventBuilder());
	}

	/**
	 * @param GrantPolicy $grants policy the series admission reads
	 * @return RecurringSeries the production repetition over that policy
	 */
	public static function series(GrantPolicy $grants): RecurringSeries {
		return new RecurringSeries($grants, new RecurrenceInput(new DateInput()), new RecurrenceWriter(), new SeriesSample());
	}

	/**
	 * @param GrantPolicy $grants policy the series change admission reads
	 * @return SeriesEdit the production change of a whole series over that policy
	 */
	public static function seriesEdit(GrantPolicy $grants): SeriesEdit {
		return new SeriesEdit($grants, new EventBuilder(), new StoredRepetition(), new RecurrenceInput(new DateInput()), new RecurrenceWriter(), new SeriesSample());
	}

	/**
	 * @param ScopedCalendarAccess $access Existing fixture calendar admission.
	 * @param SharedGuard $guard Existing shared confirmation.
	 * @param CalendarDav $dav Fixture native write port.
	 * @param CalendarStore $store Fixture read port.
	 * @param EventRepository $events Existing parser/classification/ETag admission.
	 * @param EventBuilder $builder Existing component writer.
	 * @param EventMapper $mapper Existing output mapper.
	 * @param DateInput $dates Existing date parsing.
	 * @param AttendeeResolver $attendees Fixture accounts, including actor addresses.
	 * @param Scheduling $scheduling Existing invitation configuration.
	 * @param ITimeFactory $time Fixture clock.
	 * @param GrantPolicy $grants The same grant mock re-read by preview and effect.
	 * @param \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity $capacity Fixture read-only native admission port.
	 * @return OccurrenceDraft Production occurrence path, without replacing its collaborators with a permissive test implementation.
	 */
	public static function occurrenceDraft(ScopedCalendarAccess $access, SharedGuard $guard, CalendarDav $dav, CalendarStore $store,
		EventRepository $events, EventBuilder $builder, EventMapper $mapper, DateInput $dates, AttendeeResolver $attendees,
		Scheduling $scheduling, ITimeFactory $time, GrantPolicy $grants, \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity $capacity, \OCA\Mcp\Modules\Calendar\Composing\EventGuestChange $guestChanges): OccurrenceDraft {
		$locator = new OccurrenceLocator();
		return new OccurrenceDraft($access, $guard, $events, $locator, new OccurrencePolicy($grants, $attendees),
			new OccurrenceEdit($builder, $dates, $attendees, $guestChanges), new OccurrenceReceipt($dav, $store, $events, $locator, $builder, $mapper, $scheduling), $time, $capacity);
	}
}
