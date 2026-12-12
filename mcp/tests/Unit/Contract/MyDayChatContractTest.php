<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\ModuleDenial;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\GrantUnknown;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Apps\ChatAppResources;
use OCA\Mcp\Mcp\Tools\CatalogModule;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Mcp\Tools\UnknownToolException;
use OCA\Mcp\Modules\Routines\MyDay\MyDayHandler;
use OCA\Mcp\Modules\Routines\MyDay\MyDaySanitizer;
use OCA\Mcp\Modules\Routines\Presentation\MyDaySchema;
use OCA\Mcp\Modules\Routines\Tools\MyDay;
use OCA\Mcp\Platform\MyDay\{MyDayCalendarRead, MyDayMailRead, MyDaySources, MyDayTalkRead, MyDayTasksRead};
use OCA\Mcp\Platform\Time\UserTimezone;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Contract tests for routines_my_day: moduleGrantsAnyOf (3 mandatory cases + 3-valued errors),
 * text vs structuredContent off-switch, UP-4 third-party neutralization, and output caps.
 */
final class MyDayChatContractTest extends TestCase {
	/** Case 1: none of the 4 read grants -> tool disappears from tools/list and calls are refused. */
	public function testHiddenAndRefusedWhenNoneOfTheFourGrantsAreAllowed(): void {
		$spy = new MyDayPortSpy();
		$registry = $this->registry($spy, grants: [], guestApps: null);

		self::assertNotContains(MyDaySchema::TOOL, array_column($registry->list('alice'), 'name'));
		try {
			$registry->call(MyDaySchema::TOOL, [], 'alice');
			self::fail('Expected UnknownToolException');
		} catch (UnknownToolException) {
			self::assertSame([], $spy->calls);
		}
	}

	public function testExplicitRoutinesModuleDenialVetoesAnAllowedCalendarGrant(): void {
		$store = new InMemoryConfig();
		$store->user['alice'][GrantPolicy::APP]['grant_calendar_read'] = '1';
		$policy = InMemoryConfig::policy($store->mock($this), new InMemoryOAuthStore());
		$spy = new MyDayPortSpy();
		$registry = $this->registry($spy, grants: [], guestApps: null, policy: $policy);

		self::assertContains(MyDaySchema::TOOL, array_column($registry->list('alice'), 'name'));
		$policy->within('alice', function () use ($registry, $store): void {
			self::assertContains(MyDaySchema::TOOL, array_column($registry->list('alice'), 'name'));
			$store->user['alice'][GrantPolicy::APP][ModuleDenial::key('routines')] = '1';
			self::assertContains(MyDaySchema::TOOL, array_column($registry->list('alice'), 'name'));
		});
		self::assertTrue($policy->granted('alice', 'calendar', 'read'));
		self::assertNotContains(MyDaySchema::TOOL, array_column($registry->list('alice'), 'name'));

		try {
			$registry->call(MyDaySchema::TOOL, [], 'alice');
			self::fail('Expected UnknownToolException');
		} catch (UnknownToolException) {
			self::assertSame([], $spy->calls);
		}
	}

	/** Case 2: only one grant allowed -> tool is visible and reads only that block. */
	public function testSingleGrantReadsOnlyAllowedBlockAndMarksOthersUnavailable(): void {
		$spy = new MyDayPortSpy();
		$registry = $this->registry($spy, grants: ['calendar' => true], guestApps: null);

		$listed = array_column($registry->list('alice', true), null, 'name');
		self::assertArrayHasKey(MyDaySchema::TOOL, $listed);
		self::assertSame(['resourceUri' => ChatAppResources::MY_DAY_URI, 'visibility' => ['model']], $listed[MyDaySchema::TOOL]['_meta']['ui']);

		$textOnly = $registry->call(MyDaySchema::TOOL, [], 'alice', false);
		self::assertArrayNotHasKey('structuredContent', $textOnly);
		$decoded = json_decode($textOnly['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertTrue($decoded['calendar']['available']);
		self::assertSame(['available' => false], $decoded['tasks']);
		self::assertSame(['available' => false], $decoded['mail']);
		self::assertSame(['available' => false], $decoded['talk']);
		self::assertSame(['calendar'], $spy->calls);

		$withApp = $registry->call(MyDaySchema::TOOL, [], 'alice', true);
		self::assertSame($textOnly['content'], $withApp['content']);
		self::assertSame($decoded['calendar'], $withApp['structuredContent']['myDay']['calendar']);
		self::assertSame(['available' => false], $withApp['structuredContent']['myDay']['mail']);
		// UP-3: legacy clients preferring structuredContent retain the top-level fields from text JSON.
		self::assertSame('2026-12-12', $withApp['structuredContent']['date']);
		self::assertTrue($withApp['structuredContent']['untrustedContent']);
	}

	/** Case 3: Guests blocking an app hides the tool when it was the only grant, or marks just that block unavailable. */
	public function testGuestsBlockingAppMarksThatBlockUnavailableOrHidesTool(): void {
		$spy = new MyDayPortSpy();
		$blockedOnly = $this->registry($spy, grants: ['calendar' => true], guestApps: ['dav']);
		self::assertNotContains(MyDaySchema::TOOL, array_column($blockedOnly->list('alice'), 'name'));

		$partial = $this->registry($spy, grants: ['calendar' => true, 'mail' => true], guestApps: ['calendar']);
		self::assertContains(MyDaySchema::TOOL, array_column($partial->list('alice'), 'name'));
		$result = $partial->call(MyDaySchema::TOOL, [], 'alice', true);
		$decoded = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertTrue($decoded['calendar']['available']);
		self::assertSame(['available' => false], $decoded['mail']);
		self::assertSame(['calendar'], $spy->calls);
	}

	/** 3-valued semantics: GrantUnknown propagates when no usable allow exists; PolicyUnavailable always propagates. */
	public function testThreeValuedSemanticsForModuleGrantsAnyOf(): void {
		foreach ([true, false] as $enabled) {
			$accessUnknown = $this->access(
				static function (string $uid, string $module): bool {
					if ($module === 'calendar') {
						throw new GrantUnknown('group unknown');
					}
					return false;
				},
				null,
				$enabled,
			);
			try {
				$accessUnknown->allowed(MyDay::definition()->toArray(), 'alice');
				self::fail('Expected GrantUnknown');
			} catch (GrantUnknown) {
				$this->addToAssertionCount(1);
			}
		}

		$accessUnknownPlusAllow = $this->access(
			static function (string $uid, string $module): bool {
				if ($module === 'calendar') {
					throw new GrantUnknown('group unknown');
				}
				return $module === 'mail';
			},
			null,
		);
		self::assertTrue($accessUnknownPlusAllow->allowed(MyDay::definition()->toArray(), 'alice'));

		$accessUnavailableFirst = $this->access(
			static function (string $uid, string $module): bool {
				if ($module === 'calendar') {
					throw new PolicyUnavailable('db down');
				}
				return true;
			},
			null,
		);
		$this->expectException(PolicyUnavailable::class);
		$accessUnavailableFirst->allowed(MyDay::definition()->toArray(), 'alice');
	}

	/** UP-4 neutralization: preserves ZWNJ, ZWJ, soft hyphen and leading BOM; marks bidi, tags, ZWSP and controls with U+FFFD. */
	public function testThirdPartyNeutralizationFollowsUp4Rule(): void {
		$bom = "\u{FEFF}";
		$zwnj = "می\u{200C}خواهم";
		$zwj = "👨\u{200D}👩\u{200D}👧";
		$shy = "soft\u{00AD}hyphen";
		self::assertSame($bom . $zwnj, MyDaySanitizer::text($bom . $zwnj));
		self::assertSame($zwj, MyDaySanitizer::text($zwj));
		self::assertSame($shy, MyDaySanitizer::text($shy));

		$bidi = MyDaySanitizer::text("Invoice\u{202E}txt.exe");
		self::assertSame("Invoice\u{FFFD}txt.exe", $bidi);
		$tag = MyDaySanitizer::text("Hi\u{E0041}\u{E0042}there");
		self::assertSame("Hi\u{FFFD}there", $tag);
		$zwsp = MyDaySanitizer::text("zero\u{200B}width");
		self::assertSame("zero\u{FFFD}width", $zwsp);
		$midBom = MyDaySanitizer::text("mid\u{FEFF}bom");
		self::assertSame("mid\u{FFFD}bom", $midBom);
		$ctrl = MyDaySanitizer::text("line1\nline2\x00end");
		self::assertSame("line1\u{FFFD}line2\u{FFFD}end", $ctrl);
		self::assertSame("a\n\tb", MyDaySanitizer::optional("a\r\n\tb", multiline: true));
		$long = MyDaySanitizer::text(str_repeat('a', 200), 20);
		self::assertSame(20, mb_strlen($long, 'UTF-8'));
		self::assertStringEndsWith('…', $long);
	}

	/** The wire payload across all 4 blocks stays bounded. */
	public function testFullBlocksKeepTheWirePayloadBounded(): void {
		$spy = new MyDayPortSpy(fullLoad: true);
		$registry = $this->registry($spy, grants: ['calendar' => true, 'tasks' => true, 'mail' => true, 'talk' => true], guestApps: null);

		$result = $registry->call(MyDaySchema::TOOL, [], 'alice', true);

		$view = $result['structuredContent']['myDay'];
		self::assertCount(MyDayHandler::MAX_EVENTS, $view['calendar']['events']);
		self::assertCount(MyDayHandler::MAX_TASKS, $view['tasks']['tasks']);
		self::assertCount(MyDayHandler::MAX_MAIL, $view['mail']['messages']);
		self::assertCount(MyDayHandler::MAX_TALK, $view['talk']['conversations']);
		self::assertTrue($view['calendar']['events'][0]['participates']);
		self::assertArrayNotHasKey('summary', $view['calendar']['events'][7]);
		self::assertTrue($view['calendar']['events'][7]['redacted']);
		self::assertTrue($view['talk']['mentionScanLimited']);
	}

	/**
	 * @param array<string, bool> $grants module => allowed for read
	 * @param list<string>|null $guestApps allowed apps when actor is a Guest, or null if not a Guest
	 * @param GrantPolicy|null $policy real persisted policy for storage-backed cases
	 */
	private function registry(MyDayPortSpy $spy, array $grants, ?array $guestApps, ?GrantPolicy $policy = null): ToolRegistry {
		if ($policy === null) {
			$policy = $this->createMock(GrantPolicy::class);
			$policy->method('granted')->willReturnCallback(static fn (string $uid, string $module, string $op): bool => $op === 'read' && ($grants[$module] ?? false));
			$policy->method('grantedAny')->willReturnCallback(static fn (string $uid, string $module, array $ops): bool => in_array('read', $ops, true) && ($grants[$module] ?? false));
		}
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));
		$guests = null;
		if ($guestApps !== null) {
			$guests = $this->createMock(GuestRestrictions::class);
			$guests->method('allowsApp')->willReturnCallback(static fn (string $uid, string $app): bool => $app === '' || in_array($app, $guestApps, true));
		}
		$access = new ToolAccess($policy, $apps, $users, $guests, new CapabilityRegistry([], new NullLogger()));
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('America/Sao_Paulo');
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('now')->willReturn(new DateTimeImmutable('2026-12-12T12:00:00Z'));

		$sources = new MyDaySources(
			calendar: $spy->calendar($access),
			tasks: $spy->tasks($access),
			mail: $spy->mail($access),
			talk: $spy->talk($access),
		);
		$tool = new MyDay(new MyDayHandler($sources, new UserTimezone($config), $clock, new NullLogger()));
		$container = new class ($tool) implements ContainerInterface {
			public function __construct(private MyDay $tool) {}
			public function get(string $id): mixed { return $this->tool; }
			public function has(string $id): bool { return $id === MyDay::class; }
		};
		$module = new class ($container) extends CatalogModule {
			public static function catalog(): array { return [MyDay::class]; }
		};
		return new ToolRegistry([$module], $policy, $apps, $users, new NullLogger(), $guests);
	}

	private function access(callable $granted, ?array $guestApps, bool $enabled = true): ToolAccess {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willReturnCallback($granted);
		$policy->method('grantedAny')->willReturnCallback(static fn (string $uid, string $module, array $ops): bool => $granted($uid, $module, $ops[0] ?? 'read'));
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn($enabled);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));
		$guests = null;
		if ($guestApps !== null) {
			$guests = $this->createMock(GuestRestrictions::class);
			$guests->method('allowsApp')->willReturnCallback(static fn (string $uid, string $app): bool => $app === '' || in_array($app, $guestApps, true));
		}
		return new ToolAccess($policy, $apps, $users, $guests, new CapabilityRegistry([], new NullLogger()));
	}
}

/** Deterministic ports enforcing per-block ToolAccess and recording every executed read. */
final class MyDayPortSpy {
	/** @var list<string> */
	public array $calls = [];

	public function __construct(private bool $fullLoad = false) {
	}

	public function calendar(ToolAccess $access): MyDayCalendarRead {
		return new class ($this, $access, $this->fullLoad) implements MyDayCalendarRead {
			public function __construct(private MyDayPortSpy $spy, private ToolAccess $access, private bool $full) {}
			public function today(string $userId, DateTimeImmutable $dayStart, DateTimeImmutable $dayEnd, int $limit): ?array {
				if (!$this->access->allowed(['module' => 'calendar', 'operation' => 'read', 'app' => 'calendar'], $userId)) { return null; }
				$this->spy->calls[] = 'calendar';
				$events = [];
				$count = $this->full ? 12 : 1;
				for ($i = 0; $i < $count; $i++) {
					$redacted = $this->full && $i === 7;
					$row = ['start' => '2026-12-12T12:00:00Z', 'end' => '2026-12-12T12:30:00Z', 'allDay' => false, 'calendarName' => 'Work', 'color' => '#0082c9', 'availability' => 'busy', 'redacted' => $redacted];
					if (!$redacted) { $row += ['summary' => "Event $i\u{202E}", 'informative' => false, 'participates' => $i === 0]; }
					$events[] = $row;
				}
				return ['count' => $count, 'events' => $events, 'truncated' => $count > $limit];
			}
		};
	}

	public function tasks(ToolAccess $access): MyDayTasksRead {
		return new class ($this, $access, $this->fullLoad) implements MyDayTasksRead {
			public function __construct(private MyDayPortSpy $spy, private ToolAccess $access, private bool $full) {}
			public function due(string $userId, DateTimeImmutable $dayStart, DateTimeImmutable $dayEnd, int $limit): ?array {
				if (!$this->access->allowed(['module' => 'tasks', 'operation' => 'read', 'app' => 'dav'], $userId)) { return null; }
				$this->spy->calls[] = 'tasks';
				$tasks = [];
				$count = $this->full ? 12 : 1;
				for ($i = 0; $i < $count; $i++) {
					$tasks[] = ['summary' => "Task $i", 'due' => '2026-12-12', 'allDay' => true, 'overdue' => $i < 4, 'priority' => 1, 'calendarName' => 'Work'];
				}
				return ['overdueCount' => 4, 'todayCount' => $count - 4, 'tasks' => $tasks, 'truncated' => $count > $limit];
			}
		};
	}

	public function mail(ToolAccess $access): MyDayMailRead {
		return new class ($this, $access, $this->fullLoad) implements MyDayMailRead {
			public function __construct(private MyDayPortSpy $spy, private ToolAccess $access, private bool $full) {}
			public function unread(string $userId, DateTimeZone $timeZone, int $limit): ?array {
				if (!$this->access->allowed(['module' => 'mail', 'operation' => 'read', 'app' => 'mail'], $userId)) { return null; }
				$this->spy->calls[] = 'mail';
				$messages = [];
				$count = $this->full ? 6 : 1;
				for ($i = 0; $i < $count; $i++) {
					$messages[] = ['sender' => "Sender $i", 'subject' => "Subject $i", 'date' => '2026-12-12T10:00:00Z'];
				}
				return ['unreadCount' => 25, 'countExact' => true, 'messages' => $messages, 'truncated' => true];
			}
		};
	}

	public function talk(ToolAccess $access): MyDayTalkRead {
		return new class ($this, $access, $this->fullLoad) implements MyDayTalkRead {
			public function __construct(private MyDayPortSpy $spy, private ToolAccess $access, private bool $full) {}
			public function unread(string $userId, int $limit): ?array {
				if (!$this->access->allowed(['module' => 'talk', 'operation' => 'read', 'app' => 'spreed'], $userId)) { return null; }
				$this->spy->calls[] = 'talk';
				$conversations = [];
				$count = $this->full ? 8 : 1;
				for ($i = 0; $i < $count; $i++) {
					$conversations[] = ['roomName' => "Room $i", 'unreadCount' => 4, 'mentions' => $i === 0 ? 2 : 0, 'inspected' => $i < 5, 'author' => 'Bruno', 'preview' => '@alice review'];
				}
				return ['unreadConversations' => $count, 'conversationsExact' => !$this->full, 'mentionCount' => 2, 'mentionScanLimited' => $this->full, 'conversations' => $conversations, 'truncated' => $count > $limit];
			}
		};
	}
}
