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
use OCA\Mcp\Modules\Calendar\Locating\{Classification, EventExpander, EventRepository, ScopedCalendarAccess};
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
use OCA\Mcp\Tests\Unit\SqliteDatabase;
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

	public function testFullMyDayUsesTheFourAdaptersWithBoundedQueriesAndExpansion(): void {
		$db = $this->calendarDatabase();
		[$calendar, $tasks, $access, $zones] = $this->davAdapters($db);
		for ($id = 1000; $id < 1100; $id++) {
			$this->event($db, $id, match ($id) { 1000 => 'PRIVATE', 1001 => 'CONFIDENTIAL', default => 'PUBLIC' });
		}
		for ($id = 1; $id <= 380; $id++) {
			$this->task($db, $id, 0);
		}
		$talkDB = new SqliteDatabase($this, []);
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
		$talk = $this->buildTalkMyDay($rooms, $comments, granted: true, db: $talkDB);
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
		self::assertSame([6, 51], [$talkDB->queryCount, $talkDB->queryRows]);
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

	private function davAdapters(SqliteDatabase $db): array {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willReturn(true);
		$policy->method('grantedAny')->willReturn(true);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));
		$access = new ToolAccess($policy, $apps, $users, null, new CapabilityRegistry([], new NullLogger()));
		$calendars = $this->createMock(ScopedCalendarAccess::class);
		$calendars->method('visible')->with('alice')->willReturn([new Calendar(1, 'shared', 'Shared', 'bob', 'principals/users/bob', false, '/dav/shared/')]);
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

	private function object(SqliteDatabase $db, int $id, string $type, int $classification, string $content): void {
		$db->dbal->insert('calendarobjects', ['id' => $id, 'uri' => "$id.ics", 'etag' => 'v1', 'calendarid' => 1,
			'calendartype' => 0, 'componenttype' => $type, 'classification' => $classification,
			'firstoccurence' => 1797076800, 'lastoccurence' => 1797080400,
			'calendardata' => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" . $content . "END:VCALENDAR\r\n"]);
	}
}
