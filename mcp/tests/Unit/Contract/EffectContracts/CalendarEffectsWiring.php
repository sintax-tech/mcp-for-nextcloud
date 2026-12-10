<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use DateTimeImmutable;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCA\Mcp\Tests\Unit\Tools\Calendar\FakeCalendarStore;
use OCA\Mcp\Tests\Unit\Tools\Calendar\ScopeStub;
use OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver;
use OCA\Mcp\Modules\Calendar\Writing\CalendarDav;
use OCA\Mcp\Modules\Calendar\Approval\CalendarDraftApproval;
use OCA\Mcp\Modules\Calendar\CalendarModule;
use OCA\Mcp\Modules\Calendar\CalendarMeetingSteps;
use OCA\Mcp\Modules\Calendar\Creation\CreateEventHandler;
use OCA\Mcp\Modules\Calendar\Creation\CreateEventPreview;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Modules\Calendar\Locating\Classification;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Locating\EventExpander;
use OCA\Mcp\Modules\Calendar\Presentation\EventMapper;
use OCA\Mcp\Modules\Calendar\Moving\EventRelocator;
use OCA\Mcp\Modules\Calendar\Locating\EventRepository;
use OCA\Mcp\Modules\Calendar\Creation\CreateEventDraft;
use OCA\Mcp\Modules\Calendar\Deletion\DeleteEventDraft;
use OCA\Mcp\Modules\Calendar\Reading\ListCalendarsHandler;
use OCA\Mcp\Modules\Calendar\Reading\ListEventsHandler;
use OCA\Mcp\Modules\Calendar\Moving\MoveEventDraft;
use OCA\Mcp\Modules\Calendar\Moving\TransferEventDraft;
use OCA\Mcp\Modules\Calendar\Editing\UpdateEventDraft;
use OCA\Mcp\Modules\Calendar\Scheduling\Scheduling;
use OCA\Mcp\Modules\Calendar\Scheduling\AvailabilityCheck;
use OCA\Mcp\Modules\Calendar\Scheduling\CollisionCheck;
use OCA\Mcp\Modules\Calendar\Scheduling\PlanWarnings;
use OCA\Mcp\Modules\Calendar\Scheduling\SharedCalendarFinder;
use OCA\Mcp\Modules\Calendar\Approval\SharedGuard;
use OCA\Mcp\Modules\Calendar\Writing\TrashPolicy;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Mcp\Modules\Calendar\AvailabilitySource;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The Calendar module of one request, wired as the container autowires it (every handler, the draft approval with its
 * plan warnings and the account timezone, the plan renderer) over a persistent {@see FakeCalendarStore} and a CalDAV
 * double. The clock is frozen, so an object the module builds carries the same DTSTAMP on every run.
 */
final class CalendarEffectsWiring {
	/** The moment every request of the effect contracts happens at. */
	public const NOW = '2026-03-10T12:00:00Z';
	/** {@see self::NOW} as an iCalendar DTSTAMP. */
	public const STAMP = '20260310T120000Z';

	/** Static builder only. */
	private function __construct() {
	}

	/**
	 * @param TestCase $test the running test, owner of the mocks
	 * @param FakeCalendarStore $store the calendars and objects, persistent across requests
	 * @param CalendarDav $dav the write pipeline double
	 * @param IConfig $config the configuration of the gate (account timezone, calendar retention)
	 * @param IUserManager $users the accounts the module resolves owners and guests with
	 * @param \OCA\Mcp\Access\Grants\GrantPolicy|null $cancellationGrants Real endpoint grants for the cancellation transcript.
	 * @return CalendarModule the module of one request
	 */
	public static function module(TestCase $test, FakeCalendarStore $store, CalendarDav $dav, IConfig $config, IUserManager $users, ?\OCA\Mcp\Access\Grants\GrantPolicy $cancellationGrants = null): CalendarModule {
		['access' => $access, 'repository' => $repository, 'classification' => $classification, 'mapper' => $mapper, 'dates' => $dates,
			'time' => $time, 'logger' => $logger, 'guard' => $guard, 'builder' => $builder, 'attendees' => $attendees, 'scheduling' => $scheduling,
			'relocator' => $relocator, 'create' => $create, 'approval' => $approval] = self::parts($test, $store, $dav, $config, $users);
		return \OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestModule::build(
			new ListCalendarsHandler($access),
			new ListEventsHandler($access, $store, $repository, $classification, new EventExpander(), $mapper, $dates, $time, $logger),
			$create,
			new UpdateEventDraft($access, $guard, $dav, $store, $repository, $builder, $mapper, $dates, $attendees, $scheduling, $time, \OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceDoubles::seriesEdit(self::mock($test, \OCA\Mcp\Access\Grants\GrantPolicy::class)), self::mock($test, \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity::class),
				\OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceDoubles::occurrenceDraft($access, $guard, $dav, $store, $repository, $builder, $mapper, $dates, $attendees, $scheduling, $time, self::mock($test, \OCA\Mcp\Access\Grants\GrantPolicy::class), self::mock($test, \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity::class), \OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceDoubles::guests($test, $attendees)),
				\OCA\Mcp\Tests\Unit\Modules\Calendar\SeriesSplitDoubles::draft($test, $access, $guard, $dav, $store, $repository, $attendees, $time, $cancellationGrants ?? self::mock($test, \OCA\Mcp\Access\Grants\GrantPolicy::class), self::mock($test, \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity::class)), \OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceDoubles::guests($test, $attendees)),
			new MoveEventDraft($access, $relocator, $guard),
			new DeleteEventDraft($access, $guard, $dav, $store, $repository, new TrashPolicy($config), $scheduling),
			new TransferEventDraft($relocator),
			$approval,
			\OCA\Mcp\Tests\Unit\Modules\Calendar\CancellationDoubles::draft($access, $guard, $dav, $store, $repository, $builder, $attendees, $scheduling, $time,
				$cancellationGrants ?? self::mock($test, \OCA\Mcp\Access\Grants\GrantPolicy::class), self::mock($test, \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity::class)),
		);
	}

	/**
	 * The event step of a meeting over the same store and CalDAV double, through the work classes of
	 * calendar_create_event, as the container autowires CalendarMeetingSteps.
	 *
	 * @param TestCase $test the running test, owner of the mocks
	 * @param FakeCalendarStore $store the calendars and objects, persistent across requests
	 * @param CalendarDav $dav the write pipeline double
	 * @param IConfig $config the configuration of the gate
	 * @param IUserManager $users the accounts the module resolves owners and guests with
	 * @param ToolAccess $access the gate's own grant, Guests and app decision
	 * @return CalendarMeetingSteps the Calendar port of one request
	 */
	public static function meetingSteps(TestCase $test, FakeCalendarStore $store, CalendarDav $dav, IConfig $config, IUserManager $users, ToolAccess $access): CalendarMeetingSteps {
		['create' => $create, 'approval' => $approval] = self::parts($test, $store, $dav, $config, $users);
		return new CalendarMeetingSteps($access, new CreateEventPreview($approval, $create), new CreateEventHandler($approval, $create), new NullLogger());
	}

	/**
	 * @param TestCase $test the running test, owner of the mocks
	 * @param FakeCalendarStore $store the calendars and objects, persistent across requests
	 * @param CalendarDav $dav the write pipeline double
	 * @param IConfig $config the configuration of the gate
	 * @param IUserManager $users the accounts the module resolves owners and guests with
	 * @return array<string, object> the collaborators of one request, shared by the module and the meeting port
	 */
	private static function parts(TestCase $test, FakeCalendarStore $store, CalendarDav $dav, IConfig $config, IUserManager $users): array {
		$time = self::mock($test, ITimeFactory::class);
		$time->method('now')->willReturnCallback(static fn (): DateTimeImmutable => new DateTimeImmutable(self::NOW));
		$appConfig = self::mock($test, IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(static fn (string $app, string $key, string $default = ''): string => $default);
		$logger = new NullLogger();
		$access = ScopeStub::access($store);
		$classification = new Classification();
		$repository = new EventRepository($store, $classification, \OCA\Mcp\Tests\Unit\Modules\Calendar\EventRuleDoubles::empty($test));
		$dates = new DateInput();
		$mapper = new EventMapper();
		$builder = new EventBuilder();
		$guard = new SharedGuard($users);
		$attendees = new AttendeeResolver($users);
		$scheduling = new Scheduling($appConfig, \OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceDoubles::disclosure($test, $users));
		$relocator = new EventRelocator($access, $store, $dav, $repository);
		$zones = new UserTimezone($config);
		$availability = self::mock($test, AvailabilitySource::class);
		$availability->method('checkAvailability')->willReturn([]);
		$groups = self::mock($test, IGroupManager::class);
		$groups->method('getUserGroupIds')->willReturn([]);
		$warnings = new PlanWarnings(
			new CollisionCheck($store, $repository, $classification, new EventExpander(), $logger),
			new AvailabilityCheck($availability, $users, $logger),
			new SharedCalendarFinder($access, $store, $users, $groups),
			$attendees,
			$builder,
			$users,
			$logger,
			$zones,
		);
		$create = new CreateEventDraft($access, $guard, $dav, $store, $repository, $builder, $mapper, $dates, $scheduling, $time, \OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceDoubles::series(self::mock($test, \OCA\Mcp\Access\Grants\GrantPolicy::class)), self::mock($test, \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity::class), \OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceDoubles::guests($test, $attendees));
		$approval = new CalendarDraftApproval($scheduling, $builder, $guard, $warnings, $zones);
		return ['access' => $access, 'repository' => $repository, 'classification' => $classification, 'mapper' => $mapper, 'dates' => $dates,
			'time' => $time, 'logger' => $logger, 'guard' => $guard, 'builder' => $builder, 'attendees' => $attendees, 'scheduling' => $scheduling,
			'relocator' => $relocator, 'create' => $create, 'approval' => $approval];
	}

	/**
	 * @param FakeCalendarStore $store the store of the contract
	 * @param RecordingCalendarDav $dav the request log of the contract
	 * @return array{objects: array<int, list<string>>, dav: list<string>} live iCalendar text per calendar id, in
	 *     storage order and without the random object names, and the dispatched requests
	 */
	public static function state(FakeCalendarStore $store, RecordingCalendarDav $dav): array {
		$objects = [];
		foreach ($store->objects as $calendarId => $rows) {
			$objects[$calendarId] = array_values(array_map(static fn (array $row): string => $row['data'],
				array_filter($rows, static fn (array $row): bool => !$row['deleted'])));
		}
		return ['objects' => $objects, 'dav' => $dav->log];
	}

	/**
	 * @param TestCase $test the running test
	 * @param class-string $class type to mock
	 * @return MockObject mock owned by the running test
	 */
	private static function mock(TestCase $test, string $class): MockObject {
		return (new \ReflectionMethod($test, 'createMock'))->invoke($test, $class);
	}
}
