<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\EventRuleSnapshot;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Discovery\{CapabilityRegistry, ToolAccess};
use OCA\Mcp\Modules\Calendar\CalendarMyDay;
use OCA\Mcp\Modules\Calendar\Integration\SchedulingAddresses;
use OCA\Mcp\Modules\Calendar\Locating\{Classification, EventExpander, EventRepository, ScopedCalendarAccess, SubscriptionAccess};
use OCA\Mcp\Modules\Calendar\Presentation\{AgendaView, EventMapper};
use OCA\Mcp\Modules\Routines\MyDay\MyDayHandler;
use OCA\Mcp\Modules\Tasks\Composing\TaskData;
use OCA\Mcp\Modules\Tasks\Locating\TaskRowReader;
use OCA\Mcp\Modules\Tasks\TasksMyDay;
use OCA\Mcp\Platform\Dav\{CalDavDayObjects, Calendar};
use OCA\Mcp\Platform\MyDay\MyDaySources;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCA\Mcp\Tests\Unit\Access\Visibility\OutputReferenceFilters;
use OCA\Mcp\Tests\Unit\Modules\Mail\MyDayMailFixture;
use OCA\Mcp\Tests\Unit\Modules\Talk\MyDayTalkFixture;
use OCA\Mcp\Tests\Unit\Modules\Calendar\TokenFeedFixture;
use OCA\Mcp\Tests\Unit\SqliteDatabase;
use OCA\Mcp\Tests\Unit\Tools\Calendar\ScopeStub;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

final class MyDayAdaptersTest extends TestCase {
	use MyDayMailFixture;
	use MyDayTalkFixture;

	private const DAY = '2026-12-12';

	public function testSharedTasksDoNotCountProtectedRowsAtTheScanLimit(): void {
		$db = $this->calendarDatabase();
		[, $tasks] = $this->davAdapters($db);
		$day = new DateTimeImmutable(self::DAY . 'T00:00:00Z');
		$tomorrow = $day->modify('+1 day');

		for ($i = 1; $i <= 200; $i++) {
			$this->task($db, $i * 10, 0, due: $i === 200);
		}
		$before = $tasks->due('alice', $day, $tomorrow, 8);
		self::assertFalse($before['truncated']);
		self::assertSame(200, $before['scannedCount']);
		self::assertSame(['Task 2000'], array_column($before['tasks'], 'summary'));

		foreach ([1, 2, 2001, 2002] as $id) {
			$this->task($db, $id, $id % 2 === 0 ? 1 : 2);
		}
		$this->task($db, 1991, 0, hiddenOverride: true);
		self::assertSame($before, $tasks->due('alice', $day, $tomorrow, 8));

		$this->task($db, 2003, 0);
		self::assertTrue($tasks->due('alice', $day, $tomorrow, 8)['scanLimited']);
	}

	public function testRawTaskBudgetIncludesRowsThatCannotBeRead(): void {
		$db = $this->calendarDatabase();
		[, $tasks] = $this->davAdapters($db);
		for ($id = 1; $id <= TasksMyDay::MAX_ROWS; $id++) {
			if ($id % 2 === 0) {
				$this->task($db, $id, 0, hiddenOverride: true);
			} else {
				$this->object($db, $id, 'VTODO', null, "BEGIN:VTODO\r\nSUMMARY:Legacy object without a UID\r\nEND:VTODO\r\n");
			}
		}
		$this->task($db, TasksMyDay::MAX_ROWS + 1, 0);
		$day = new DateTimeImmutable(self::DAY . 'T00:00:00Z');
		$result = $tasks->due('alice', $day, $day->modify('+1 day'), 8);

		self::assertTrue($result['scanLimited']);
		self::assertTrue($result['truncated']);
		self::assertSame(0, $result['scannedCount']);
		self::assertSame([], $result['tasks']);
		self::assertSame(TasksMyDay::MAX_ROWS, $db->queryRows);
	}

	public function testOldBirthdaySeriesCannotConsumeTheOtherCalendarsBudget(): void {
		$db = $this->calendarDatabase();
		$birthdays = new Calendar(1, 'birthdays', 'Birthdays', 'alice', 'principals/users/alice', false, '/dav/birthdays/');
		$personal = new Calendar(2, 'personal', 'Personal', 'alice', 'principals/users/alice', true, '/dav/personal/');
		[$calendar] = $this->davAdapters($db, [$birthdays, $personal]);
		$day = new DateTimeImmutable(self::DAY . 'T00:00:00Z');
		$tomorrow = $day->modify('+1 day');
		for ($id = 1; $id <= 40; $id++) {
			$this->calendarFixtureEvent($db, $id, 1, 'Birthday ' . $id, new DateTimeImmutable('2000-12-13T09:00:00Z'), yearly: true);
		}
		$this->calendarFixtureEvent($db, 41, 2, 'Meeting at 14:00', $day->setTime(14, 0));

		$result = $calendar->today('alice', $day, $tomorrow, 8);
		self::assertSame(['Meeting at 14:00'], array_column($result['events'], 'summary'));
		self::assertTrue($result['scanLimited']);
		self::assertSame([3, 33], [$db->queryCount, $db->queryRows]);

		$this->calendarFixtureEvent($db, 42, 1, 'Annual event today', new DateTimeImmutable('2010-12-12T09:00:00Z'), yearly: true);
		$result = $calendar->today('alice', $day, $tomorrow, 8);
		self::assertSame(['Annual event today', 'Meeting at 14:00'], array_column($result['events'], 'summary'));
		self::assertTrue($result['scanLimited']);
	}

	/** A tokenized subscription feed URL (#93) never reaches the complete My Day result, as text or as the view. */
	public function testSubscriptionFeedUrlNeverReachesMyDay(): void {
		$db = $this->calendarDatabase();
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willReturn(true);
		$store = TokenFeedFixture::store($this, 5, 'token-feed', '');
		$feeds = (new SubscriptionAccess($store, $policy, new ScopeStub()))->visible('alice');
		self::assertCount(1, $feeds);
		[$calendar, , , $zones] = $this->davAdapters($db, $feeds);
		$day = new DateTimeImmutable(self::DAY . 'T00:00:00Z');
		$this->calendarFixtureEvent($db, 1, 5, 'Feed meeting', $day->setTime(10, 0));
		$db->dbal->update('calendarobjects', ['calendartype' => 1], ['id' => 1]);
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('now')->willReturn($day->setTime(12, 0));
		$handler = new MyDayHandler(new MyDaySources($calendar), $zones, $clock, new NullLogger());
		foreach ([false, true] as $app) {
			$result = $handler->handle('alice', $app);
			self::assertSame($app, isset($result['structuredContent']['myDay']));
			$serialized = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			self::assertStringContainsString('Feed meeting', $serialized);
			TokenFeedFixture::assertNoLeak($serialized);
		}
		TokenFeedFixture::assertNoLeak(print_r($feeds, true));
	}

	public function testUnusedCalendarSharesKeepAllSevenMeetingsIncludingTheEarliest(): void {
		$db = $this->calendarDatabase();
		[$calendar] = $this->davAdapters($db, $this->fiveCalendars());
		$day = new DateTimeImmutable(self::DAY . 'T00:00:00Z');
		$titles = [];
		foreach (range(8, 14) as $hour) {
			$titles[] = 'Meeting at ' . $hour;
			$this->calendarFixtureEvent($db, $hour, 3, 'Meeting at ' . $hour, $day->setTime($hour, 0));
		}
		$result = $calendar->today('alice', $day, $day->modify('+1 day'), 8);

		self::assertSame($titles, array_column($result['events'], 'summary'));
		self::assertSame(7, $result['count']);
		self::assertFalse($result['scanLimited']);
		self::assertFalse($result['truncated']);
		self::assertSame([6, 7], [$db->queryCount, $db->queryRows]);
	}

	public function testCalendarContinuationsUseTheStorageIdWhenStartTimesTie(): void {
		$db = $this->calendarDatabase();
		[$calendar] = $this->davAdapters($db, $this->fiveCalendars());
		$day = new DateTimeImmutable(self::DAY . 'T00:00:00Z');
		$titles = [];
		foreach ([3, 4] as $calendarId) {
			foreach (range(1, 9) as $index) {
				$id = $calendarId * 100 + $index;
				$titles[] = 'Meeting ' . $id;
				$this->calendarFixtureEvent($db, $id, $calendarId, 'Meeting ' . $id, $day->setTime(10, 0));
			}
		}
		$result = $calendar->today('alice', $day, $day->modify('+1 day'), 20);

		self::assertSame($titles, array_column($result['events'], 'summary'));
		self::assertFalse($result['scanLimited']);
		self::assertSame([7, 18], [$db->queryCount, $db->queryRows]);
	}

	/** @return list<Calendar> five admitted fixture calendars */
	private function fiveCalendars(): array {
		return array_map(static fn (int $id): Calendar =>
			new Calendar($id, 'calendar-' . $id, 'Calendar ' . $id, 'alice', 'principals/users/alice', true, '/dav/calendar-' . $id . '/'),
			range(1, 5));
	}

	public function testFullMyDayUsesTheFourAdaptersWithBoundedQueriesAndExpansion(): void {
		$db = $this->calendarDatabase();
		[$calendar, $tasks, $access, $zones] = $this->davAdapters($db);
		for ($id = 1000; $id < 1100; $id++) {
			$this->event($db, $id, match ($id) { 1000 => 'PRIVATE', 1001 => 'CONFIDENTIAL', default => 'PUBLIC' });
		}
		for ($id = 1; $id <= 380; $id++) {
			$this->task($db, $id, 0);
		}
		$rooms = $comments = [];
		for ($i = 1; $i <= 32; $i++) {
			$token = 'room' . sprintf('%04d', $i);
			$rooms[] = $this->room($token, 'Room ' . $i, 1000 - $i);
			for ($j = 1; $j <= 12; $j++) {
				$comments[$token][] = $this->comment($i * 100 + $j, 'bob', $j === 12 ? "\u{FEFF}See @alice\r\nhere\t👩‍💻" : "Message $j");
			}
		}
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('now')->willReturn(new DateTimeImmutable(self::DAY . 'T12:00:00Z'));
		$clock->method('getTime')->willReturn(1797076800);
		$mail = $this->fullMailFixture($access, $clock);
		$talk = $this->buildTalkMyDay(array_reverse($rooms), $comments, granted: true);
		$handler = new MyDayHandler(new MyDaySources($calendar, $tasks, $mail, $talk), $zones, $clock, new NullLogger());

		$start = hrtime(true);
		$result = $handler->handle('alice', true);
		$cold = (hrtime(true) - $start) / 1_000_000;
		$view = $result['structuredContent']['myDay'];
		self::assertCount(8, $view['calendar']['events']);
		self::assertTrue($view['calendar']['scanLimited']);
		self::assertTrue($view['calendar']['events'][0]['redacted']);
		self::assertArrayNotHasKey('summary', $view['calendar']['events'][0]);
		self::assertCount(8, $view['tasks']['tasks']);
		self::assertSame(200, $view['tasks']['scannedCount']);
		self::assertTrue($view['tasks']['scanLimited']);
		self::assertCount(3, $view['mail']['messages']);
		self::assertFalse($view['mail']['countExact']);
		self::assertSame("\u{FEFF}S\u{FFFD}ender", $view['mail']['messages'][0]['sender']);
		self::assertSame("Subject \u{FFFD}524", $view['mail']['messages'][0]['subject']);
		self::assertCount(5, $view['talk']['conversations']);
		self::assertSame(5, $view['talk']['mentionCount']);
		self::assertTrue($view['talk']['mentionScanLimited']);
		self::assertSame("\u{FEFF}See @alice\nhere\t👩‍💻", $view['talk']['conversations'][0]['preview']);
		$text = $result['content'][0]['text'];
		self::assertStringContainsString("\u{FEFF}See", $text);
		$decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
		self::assertSame($view['mail'], $decoded['mail']);
		self::assertSame($view['talk'], $decoded['talk']);
		self::assertSame([3, 234], [$db->queryCount, $db->queryRows]);
		self::assertSame(1, $this->roomListings);
		self::assertSame(array_map(static fn (object $room): string => $room->getToken(), array_slice($rooms, 0, 10)), $this->countedRooms);
		self::assertSame(array_fill(0, 5, 6), $this->historySizes);
		self::assertSame([5, 20], [$this->mailQueries, $this->mailRows]);
		self::assertSame(0, $this->writes);

		if (getenv('MCP_MY_DAY_MEASURE') === '1') {
			$times = [];
			for ($i = 0; $i < 30; $i++) {
				$start = hrtime(true);
				$handler->handle('alice', true);
				$times[] = (hrtime(true) - $start) / 1_000_000;
			}
			sort($times);
			fwrite(STDERR, sprintf("My Day adapters: first %.2f ms, median %.2f ms, p95 %.2f ms, text %d B\n",
				$cold, ($times[14] + $times[15]) / 2, $times[28], strlen($text)));
		}
	}

	private function calendarDatabase(): SqliteDatabase {
		$db = new SqliteDatabase($this, []);
		$db->dbal->executeStatement('CREATE TABLE calendarobjects (id INTEGER PRIMARY KEY, uri TEXT, etag TEXT, calendardata TEXT,
			calendarid INTEGER, calendartype INTEGER, componenttype TEXT, classification INTEGER, deleted_at INTEGER,
			firstoccurence INTEGER, lastoccurence INTEGER)');
		return $db;
	}

	private function davAdapters(SqliteDatabase $db, ?array $visible = null): array {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willReturn(true);
		$policy->method('grantedAny')->willReturn(true);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));
		$access = new ToolAccess($policy, $apps, $users, null, new CapabilityRegistry([], new NullLogger()));
		$calendars = $this->createMock(ScopedCalendarAccess::class);
		$visible ??= [new Calendar(1, 'shared', 'Shared', 'bob', 'principals/users/bob', false, '/dav/shared/')];
		$calendars->method('visible')->with('alice')->willReturn($visible);
		$objects = new CalDavDayObjects($db->connection());
		$repository = $this->getMockBuilder(EventRepository::class)->disableOriginalConstructor()->onlyMethods(['policySnapshot'])->getMock();
		$repository->method('policySnapshot')->willReturn(EventRuleSnapshot::fromRaw(null));
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('UTC');
		$zones = new UserTimezone($config);
		$agenda = new AgendaView($zones, $users, new SchedulingAddresses($this->createMock(ContainerInterface::class)));
		$calendar = new CalendarMyDay($access, $calendars, $objects, $repository, new Classification(), new EventExpander(), new EventMapper(), $agenda);
		$data = new TaskData();
		$tasks = new TasksMyDay($access, $calendars, $objects, $data, new TaskRowReader($data), OutputReferenceFilters::inactive($this));
		return [$calendar, $tasks, $access, $zones];
	}

	private function task(SqliteDatabase $db, int $id, int $classification, bool $due = true, bool $hiddenOverride = false): void {
		$class = ['PUBLIC', 'PRIVATE', 'CONFIDENTIAL'][$classification];
		$content = "BEGIN:VTODO\r\nUID:t$id\r\nSUMMARY:Task $id\r\nCLASS:$class\r\n";
		$content .= $due ? "DUE;VALUE=DATE:20261212\r\n" : '';
		$content .= "END:VTODO\r\n";
		if ($hiddenOverride) {
			$content .= "BEGIN:VTODO\r\nUID:t$id\r\nRECURRENCE-ID;VALUE=DATE:20261212\r\nCLASS:PRIVATE\r\nEND:VTODO\r\n";
		}
		$this->object($db, $id, 'VTODO', $classification, $content);
	}

	private function event(SqliteDatabase $db, int $id, string $class): void {
		$recurrence = $id === 1002 ? "RRULE:FREQ=MINUTELY;COUNT=900\r\n" : '';
		$clock = $id < 1002 ? '080000' : '090000';
		$content = "BEGIN:VEVENT\r\nUID:e$id\r\nDTSTART:20261212T{$clock}Z\r\nDURATION:PT1M\r\n$recurrence"
			. "SUMMARY:Event $id\r\nCLASS:$class\r\nEND:VEVENT\r\n";
		$this->object($db, $id, 'VEVENT', 0, $content);
	}

	private function calendarFixtureEvent(SqliteDatabase $db, int $id, int $calendarId, string $summary, DateTimeImmutable $start, bool $yearly = false): void {
		$value = $start->format('Ymd\THis\Z');
		$rule = $yearly ? "RRULE:FREQ=YEARLY\r\n" : '';
		$content = "BEGIN:VEVENT\r\nUID:calendar-fixture-$id\r\nDTSTART:$value\r\nDURATION:PT1H\r\n"
			. "SUMMARY:$summary\r\n$rule" . "END:VEVENT\r\n";
		$first = $start->getTimestamp();
		$last = $yearly ? 2147483647 : $start->modify('+1 hour')->getTimestamp();
		$this->object($db, $id, 'VEVENT', 0, $content, $calendarId, $first, $last);
	}

	private function object(SqliteDatabase $db, int $id, string $type, ?int $classification, string $content,
		int $calendarId = 1, int $first = 1797076800, int $last = 1797080400): void {
		$db->dbal->insert('calendarobjects', ['id' => $id, 'uri' => "$id.ics", 'etag' => 'v1', 'calendarid' => $calendarId,
			'calendartype' => 0, 'componenttype' => $type, 'classification' => $classification,
			'firstoccurence' => $first, 'lastoccurence' => $last,
			'calendardata' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" . $content . "END:VCALENDAR\r\n"]);
	}
}
