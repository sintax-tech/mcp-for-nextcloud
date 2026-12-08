<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver;
use OCA\Mcp\Modules\Calendar\CalendarModule;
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
use OCP\IAppConfig;
use OCP\Calendar\IAvailabilityResult;
use OCA\Mcp\Modules\Calendar\AvailabilitySource;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Builds the calendar module over a FakeCalendarStore with alice's and bob's calendars:
 * - alice/personal (id 1) and alice/work (id 2), owned by alice;
 * - bob/team shared with alice read-write as team_shared_by_bob (id 3);
 * - bob/private shared with alice read-only as private_shared_by_bob (id 4);
 * - contact_birthdays of alice (id 5) and a tasks-only list (id 6).
 */
abstract class CalendarTestCase extends TestCase {
	protected const ALICE = 'principals/users/alice';
	protected const BOB = 'principals/users/bob';
	protected const PERSONAL = '/remote.php/dav/calendars/alice/personal/';
	protected const WORK = '/remote.php/dav/calendars/alice/work/';
	protected const TEAM = '/remote.php/dav/calendars/alice/team_shared_by_bob/';
	protected const READONLY = '/remote.php/dav/calendars/alice/private_shared_by_bob/';
	protected const BIRTHDAYS = '/remote.php/dav/calendars/alice/contact_birthdays/';
	protected const NOW = '2026-03-10T12:00:00Z';

	protected FakeCalendarStore $store;
	/** Complete current Calendar item policy for exclusion consumer tests; null is actual config absence. */
	protected ?string $eventPolicyRaw = null;
	/** The resource scope the tools read; unrestricted unless a test restricts a module. */
	protected ScopeStub $scope;
	protected FakeCalendarDav $dav;
	protected CalendarModule $module;
	protected \OCA\Mcp\Mcp\Tools\ToolRegistry $registry;
	/** @var array<string, \OCA\Mcp\Modules\Calendar\Approval\CalendarDraft> write handlers exercised directly by domain tests */
	protected array $writeHandlers = [];
	/** The confirmation every Calendar write goes through, as the module under test uses it. */
	protected \OCA\Mcp\Modules\Calendar\Approval\CalendarDraftApproval $approval;
	/** Value returned by dav/calendarRetentionObligation. */
	protected string $retention = '';
	/** Value returned by dav/sendInvitations. */
	protected string $sendInvitations = 'yes';
	/** @var list<string> e-mail addresses the availability API reports as busy */
	protected array $busyEmails = [];
	/** @var array<string, list<array{string, string}>> busy blocks (ISO start, ISO end) per address, as the core free/busy sees them */
	protected array $busyBlocks = [];
	/** @var list<array{string, string}> ranges the availability API was asked about, as UTC ISO start and end, in order */
	protected array $availabilityAsked = [];
	/** Timezone of alice's account, as UserTimezone reads it. */
	protected string $accountTimezone = 'America/Sao_Paulo';
	/** @var array<string,string> Explicit timezone preferences for additional diagnostic actors. */
	protected array $accountTimezones = [];
	/** @var list<string> e-mail addresses the availability API gives no verdict for */
	protected array $unknownEmails = [];
	/** @var list<string> Calendar grant operations the policy answers true for in the create draft; none by default. */
	protected array $recurrenceGrants = [];
	/** Whether reading calendar.recurrence fails, as an unreadable policy does. */
	protected bool $recurrenceUnreadable = false;
	/** Whether the availability API throws. */
	protected bool $availabilityFails = false;
	/** E-mail addresses per account id, for the guest list. */
	protected array $emails = ['alice' => 'alice@example.invalid', 'bob' => 'bob@example.invalid', 'carla' => 'carla@example.invalid', 'dave' => 'dave@example.invalid'];

	/** Opt-in for external guest tests, denied for existing callers. */
	protected bool $externalGuestsGranted = false;
	/** @var list<string> Native sharing search hides these account IDs. */
	protected array $hiddenGuestAccounts = [];

	protected function setUp(): void {
		$this->store = new FakeCalendarStore();
		$this->store->addCalendar(self::ALICE, 1, 'personal', self::ALICE, ['name' => 'Pessoal']);
		$this->store->addCalendar(self::ALICE, 2, 'work', self::ALICE, ['name' => 'Trabalho']);
		$this->store->addCalendar(self::ALICE, 3, 'team_shared_by_bob', self::BOB, ['name' => 'Equipe (bob)']);
		$this->store->addCalendar(self::ALICE, 4, 'private_shared_by_bob', self::BOB, ['readOnly' => true]);
		$this->store->addCalendar(self::ALICE, 5, 'contact_birthdays', self::ALICE, ['components' => ['VEVENT']]);
		$this->store->addCalendar(self::ALICE, 6, 'tasks', self::ALICE, ['components' => ['VTODO']]);
		$this->store->addCalendar(self::ALICE, 7, 'old', self::ALICE, ['deleted' => true]);
		$this->dav = new FakeCalendarDav($this->store);
		\OCA\Mcp\L10n\Translator::use(new \OCA\Mcp\Tests\Unit\L10n\JsonL10n('pt_BR'));

		$time = $this->createMock(ITimeFactory::class);
		$time->method('now')->willReturnCallback(static fn () => new DateTimeImmutable(self::NOW));
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = '') => $app === 'dav' && $key === 'sendInvitations' ? $this->sendInvitations : $default,
		);
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(fn (string $app, string $key) => $app === 'dav' && $key === 'calendarRetentionObligation' ? $this->retention : '');
		$config->method('getSystemValueString')->willReturn('34.0.4.0');
		$logger = $this->createMock(LoggerInterface::class);

		$this->scope = new ScopeStub();
		$access = ScopeStub::access($this->store, $this->scope);
		$classification = new Classification();
		$repository = new EventRepository($this->store, $classification, \OCA\Mcp\Tests\Unit\Modules\Calendar\EventRuleDoubles::fromRaw($this, fn () => $this->eventPolicyRaw));
		$dates = new DateInput();
		$mapper = new EventMapper();
		$builder = new EventBuilder();
		$relocator = new EventRelocator($access, $this->store, $this->dav, $repository);
		$guard = new SharedGuard($this->users());
		$listCalendars = new ListCalendarsHandler($access);
		$listEvents = new ListEventsHandler($access, $this->store, $repository, $classification, new EventExpander(), $mapper, $dates, $time, $logger);
		$grants = $this->createMock(\OCA\Mcp\Access\Grants\GrantPolicy::class);
		$grants->method('granted')->willReturnCallback(fn (string $uid, string $module, string $operation): bool => $module === 'calendar' && ($operation === 'external_guests' ? $this->externalGuestsGranted : in_array($operation, $this->recurrenceGrants, true)));
		$search = $this->createMock(\OCP\Collaboration\Collaborators\ISearch::class);
		$search->method('search')->willReturnCallback(function (string $term): array {
			$matches = [];
			foreach ($this->emails as $uid => $email) {
				if (!in_array($uid, $this->hiddenGuestAccounts, true) && ($uid === $term || strcasecmp($email, $term) === 0)) {
					$matches[] = ['value' => ['shareWith' => $uid]];
				}
			}
			return [['exact' => ['users' => $matches]], false];
		});
		$accounts = new \OCA\Mcp\Modules\Calendar\Composing\InvitableGuestAccounts($search, $this->users());
		$attendees = new AttendeeResolver($this->users());
		$guestChanges = new \OCA\Mcp\Modules\Calendar\Composing\EventGuestChange($attendees, new \OCA\Mcp\Modules\Calendar\Composing\ExternalGuestAdmission($grants, $accounts, $appConfig), $builder);
		$disclosure = new \OCA\Mcp\Modules\Calendar\Presentation\GuestDisclosure($grants, $accounts);
		$scheduling = new Scheduling($appConfig, $disclosure);

		$createEvent = new CreateEventDraft($access, $guard, $this->dav, $this->store, $repository, $builder, $mapper, $dates, $scheduling, $time, \OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceDoubles::series($grants), $this->createMock(\OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity::class), $guestChanges);
		$updateEvent = new UpdateEventDraft($access, $guard, $this->dav, $this->store, $repository, $builder, $mapper, $dates, $attendees, $scheduling, $time, \OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceDoubles::seriesEdit($grants), $this->createMock(\OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity::class),
			\OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceDoubles::occurrenceDraft($access, $guard, $this->dav, $this->store, $repository, $builder, $mapper, $dates, $attendees, $scheduling, $time, $grants, $this->createMock(\OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity::class), $guestChanges),
			\OCA\Mcp\Tests\Unit\Modules\Calendar\SeriesSplitDoubles::draft($this, $access, $guard, $this->dav, $this->store, $repository, $attendees, $time, $grants, $this->createMock(\OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity::class), $guestChanges), $guestChanges);
		$moveEvent = new MoveEventDraft($access, $relocator, $guard);
		$deleteEvent = new DeleteEventDraft($access, $guard, $this->dav, $this->store, $repository, new TrashPolicy($config), $scheduling);
		$transferEvent = new TransferEventDraft($relocator);
		$cancellation = \OCA\Mcp\Tests\Unit\Modules\Calendar\CancellationDoubles::draft($access, $guard, $this->dav, $this->store, $repository, $builder,
			$attendees, $scheduling, $time, $grants, $this->createMock(\OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity::class));
		$this->writeHandlers = [
			'calendar_create_event' => $createEvent,
			'calendar_update_event' => $updateEvent,
			'calendar_move_event' => $moveEvent,
			'calendar_delete_event' => $deleteEvent,
			'calendar_transfer_event' => $transferEvent,
			'calendar_cancel_occurrence' => $cancellation,
		];
		$calendarManager = $this->createMock(AvailabilitySource::class);
		$calendarManager->method('checkAvailability')->willReturnCallback(function ($start, $end, $organizer, array $emails): array {
			$this->availabilityAsked[] = [$start->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), $end->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')];
			if ($this->availabilityFails) {
				throw new \RuntimeException('availability unavailable');
			}
			$results = [];
			foreach ($emails as $email) {
				if (in_array($email, $this->unknownEmails, true)) {
					continue;
				}
				$result = $this->createMock(IAvailabilityResult::class);
				$result->method('getAttendeeEmail')->willReturn($email);
				$result->method('isAvailable')->willReturn(!in_array($email, $this->busyEmails, true) && !$this->busyIn($email, $start, $end));
				$results[] = $result;
			}
			return $results;
		});
		$zoneConfig = $this->createMock(IConfig::class);
		$zoneConfig->method('getUserValue')->willReturnCallback(fn (string $uid) => $this->accountTimezones[$uid] ?? ($uid === 'alice' ? $this->accountTimezone : ''));
		$zoneConfig->method('getSystemValueString')->willReturn('');
		$zones = new \OCA\Mcp\Platform\Time\UserTimezone($zoneConfig);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getUserGroupIds')->willReturn([]);
		$warnings = new PlanWarnings(
			new CollisionCheck($this->store, $repository, $classification, new EventExpander(), $logger),
			new AvailabilityCheck($calendarManager, $this->users(), $logger),
			new SharedCalendarFinder($access, $this->store, $this->users(), $groups),
			$attendees,
			$builder,
			$this->users(),
			$logger,
			$zones,
			$disclosure,
		);
		$this->module = CalendarTestModule::build(
			$listCalendars,
			$listEvents,
			$createEvent,
			$updateEvent,
			$moveEvent,
			$deleteEvent,
			$transferEvent,
			$this->approval = new \OCA\Mcp\Modules\Calendar\Approval\CalendarDraftApproval($scheduling, $builder, $guard, $warnings, $zones, $disclosure),
			$cancellation,
			CalendarAvailabilityFixture::handler($this->createMock(\OCA\Mcp\Access\Grants\GrantPolicy::class), $this->users(), $this->createMock(\Psr\Container\ContainerInterface::class), $calendarManager, array_keys($this->emails)),
			CalendarAvailabilityFixture::suggestion($this->createMock(\OCA\Mcp\Access\Grants\GrantPolicy::class), $this->users(), $this->createMock(\Psr\Container\ContainerInterface::class), $calendarManager, array_keys($this->emails)),
		);
		$policy = $this->createMock(\OCA\Mcp\Access\Grants\GrantPolicy::class);
		// calendar.recurrence follows the same list as the create draft; every other grant is allowed, as before.
		$policy->method('granted')->willReturnCallback(function (string $uid, string $module, string $operation): bool {
			if ($operation === 'external_guests') { return $this->externalGuestsGranted; }
			if ($operation !== 'recurrence') { return true; }
			if ($this->recurrenceUnreadable) { throw new \OCA\Mcp\Access\Policy\PolicyUnavailable('unreadable'); }
			return in_array('recurrence', $this->recurrenceGrants, true);
		});

		// The registry admits a tool through grantedAny (its operation, or its grantAnyOf alternatives).
		$policy->method('grantedAny')->willReturn(true);
		$apps = $this->createMock(\OCP\App\IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$this->registry = new \OCA\Mcp\Mcp\Tools\ToolRegistry(
			[$this->module],
			$policy,
			$apps,
			$this->users(),
			new \Psr\Log\NullLogger(),
		);
	}

	/**
	 * @param string $email attendee address, lower case
	 * @param \DateTimeInterface $start start of the asked range
	 * @param \DateTimeInterface $end end of the asked range
	 * @return bool whether one of the busy blocks of the address overlaps the range, as the core free/busy would say
	 */
	private function busyIn(string $email, \DateTimeInterface $start, \DateTimeInterface $end): bool {
		foreach ($this->busyBlocks[$email] ?? [] as [$from, $to]) {
			if (new \DateTimeImmutable($from) < $end && new \DateTimeImmutable($to) > $start) {
				return true;
			}
		}
		return false;
	}

	protected function tearDown(): void {
		\OCA\Mcp\L10n\Translator::reset();
	}

	/**
	 * User manager resolving alice, bob and carla, for the guest list and the shared-calendar messages.
	 *
	 * @return IUserManager double
	 */
	protected function users(): IUserManager {
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(function ($uid): ?IUser {
			$names = ['alice' => 'Alice Silva', 'bob' => 'Roberto Almeida', 'carla' => 'Carla Dias', 'dave' => 'Dave Lima'];
			if (!is_string($uid) || !isset($names[$uid])) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getDisplayName')->willReturn($names[$uid]);
			$user->method('getUID')->willReturn($uid);
			$user->method('isEnabled')->willReturn(true);
			$user->method('getEMailAddress')->willReturn($this->emails[$uid] ?? null);

			return $user;
		});

		return $users;
	}

	/**
	 * @param string $body VEVENT lines (without BEGIN/END:VEVENT), "\n"-separated
	 * @param string $extra extra components after the VEVENT (e.g. overrides), already wrapped
	 * @return string iCalendar text with CRLF line endings
	 */
	protected static function ics(string $body, string $extra = ''): string {
		$text = "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//test//EN\nBEGIN:VEVENT\n" . trim($body) . "\nEND:VEVENT\n" . ($extra === '' ? '' : trim($extra) . "\n") . "END:VCALENDAR\n";
		return str_replace("\n", "\r\n", $text);
	}

	/**
	 * @param string $name tool name
	 * @param array<string, mixed> $arguments tool arguments
	 * @return array{content: list<array{type:string, text:string}>, isError?: bool}
	 */
	protected function call(string $name, array $arguments = []): array {
		// Write-handler tests stay useful while public module calls are fail-closed pending DAV proof.
		if (isset($this->writeHandlers[$name])) {
			try {
				return $this->writeHandlers[$name]->execute($arguments, 'alice');
			} catch (\OCA\Mcp\Modules\Calendar\Failures\CalendarException $exception) {
				return \OCA\Mcp\Mcp\Tools\Schema\SchemaBuilder::error($exception->getMessage());
			}
		}
		return $this->module->call($name, $arguments, 'alice');
	}

	/**
	 * @param array{content: list<array{type:string, text:string}>, isError?: bool} $result MCP result
	 * @param int $block content block index
	 * @return mixed decoded JSON of the block
	 */
	protected static function json(array $result, int $block = 0): mixed {
		self::assertArrayNotHasKey('isError', $result, $result['content'][0]['text'] ?? '');
		if ($block === 0 && isset($result['structuredContent'])) {
			return $result['structuredContent'];
		}
		return json_decode($result['content'][$block]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * @param array{content: list<array{type:string, text:string}>, isError?: bool} $result MCP result
	 * @param string $fragment expected part of the Portuguese message
	 */
	protected static function assertToolError(array $result, string $fragment): void {
		self::assertTrue($result['isError'] ?? false, 'expected isError');
		self::assertStringContainsString($fragment, $result['content'][0]['text']);
	}

	/**
	 * Asserts that no CalDAV request was dispatched at all.
	 *
	 * @return void
	 */
	protected function assertNoWrites(): void {
		self::assertSame([], $this->dav->calls);
	}
}
