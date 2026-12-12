<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use DateTime;
use DateTimeImmutable;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Modules\Talk\Integration\NativeRoomCandidates;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Integration\UnreadCounter;
use OCA\Mcp\Modules\Talk\Integration\UnreadRoomView;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Presentation\ActorNames;
use OCA\Mcp\Modules\Talk\Reading\ConversationReader;
use OCA\Mcp\Modules\Talk\Reading\MessageCursor;
use OCA\Mcp\Modules\Talk\Reading\UnreadConversations;
use OCA\Mcp\Modules\Talk\Reading\UnreadCursor;
use OCA\Mcp\Modules\Talk\Reading\UnreadMessages;
use OCA\Mcp\Modules\Talk\TalkMyDay;
use OCA\Mcp\Tests\Unit\Access\Visibility\OutputReferenceFilters;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\App\IAppManager;
use OCP\Comments\IComment;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * TalkMyDay inspects unread conversations/messages read-only: never marks read, detects mentions,
 * and sets mentionScanLimited whenever inspection hits room/message caps or skips a federated room.
 */
final class TalkMyDayTest extends TestCase {
	private int $writes = 0;

	public function testMentionDetectionNeverMarksAsReadAndPrioritizesMentions(): void {
		$roomA = $this->room('room1111', 'Equipe TI', 200);
		$roomB = $this->room('room2222', 'Geral', 300);
		$comments = [
			'room1111' => [
				$this->comment(21, 'bob', 'Oi @alice pode revisar?'),
				$this->comment(22, 'alice', 'Ignorar @alice proprio'),
			],
			'room2222' => [
				$this->comment(31, 'carol', 'Sem mencao aqui'),
			],
		];

		$talk = $this->buildTalkMyDay([$roomA, $roomB], $comments, granted: true);
		$result = $talk->unread('alice', 5);

		self::assertNotNull($result);
		self::assertSame(0, $this->writes);
		self::assertSame(2, $result['unreadConversations']);
		self::assertTrue($result['conversationsExact']);
		self::assertSame(1, $result['mentionCount']);
		self::assertFalse($result['mentionScanLimited']);
		self::assertSame(['Equipe TI', 'Geral'], array_column($result['conversations'], 'roomName'));
		self::assertSame(1, $result['conversations'][0]['mentions']);
		self::assertSame('Bruno', $result['conversations'][0]['author']);
		self::assertStringContainsString('@alice', (string)$result['conversations'][0]['preview']);
	}

	public function testMentionScanLimitedTriggersWhenUnreadMessagesExceedCapOrFederated(): void {
		$roomFed = $this->room('fed11111', 'Remota', 400, federated: true);
		$roomBig = $this->room('big11111', 'Grande', 300);
		$bigComments = [];
		for ($i = 1; $i <= 7; $i++) {
			$bigComments[] = $this->comment(100 + $i, 'bob', "Mensagem $i");
		}
		$talk = $this->buildTalkMyDay([$roomFed, $roomBig], ['big11111' => $bigComments], granted: true);
		$result = $talk->unread('alice', 5);

		self::assertNotNull($result);
		self::assertSame(0, $this->writes);
		self::assertSame(0, $result['mentionCount']);
		self::assertTrue($result['mentionScanLimited']);
		self::assertFalse($result['conversations'][0]['inspected']);
		self::assertTrue($result['conversations'][1]['inspected']);
	}

	public function testDeniedGrantReturnsNullWithoutTouchingTalk(): void {
		$talk = $this->buildTalkMyDay([], [], granted: false);
		self::assertNull($talk->unread('alice', 5));
	}

	/**
	 * @param list<object> $rooms
	 * @param array<string, list<IComment>> $commentsByToken
	 */
	private function buildTalkMyDay(array $rooms, array $commentsByToken, bool $granted): TalkMyDay {
		$alice = $this->createMock(IUser::class);
		$alice->method('getDisplayName')->willReturn('Alice Example');
		$bob = $this->createMock(IUser::class);
		$bob->method('getDisplayName')->willReturn('Bruno');
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(static fn (string $uid): ?IUser => match ($uid) {
			'alice' => $alice,
			'bob' => $bob,
			default => null,
		});

		$writeHit = function (): void {
			$this->writes++;
			throw new RuntimeException('Talk write attempted during My Day read');
		};
		$roomsByToken = [];
		foreach ($rooms as $room) {
			$roomsByToken[$room->getToken()] = $room;
		}
		$manager = new class ($rooms, $roomsByToken) {
			public function __construct(private array $rooms, private array $byToken) {}
			public function getRoomsForUser(string $userId): array { return $this->rooms; }
			public function getRoomForUserByToken(string $token, ?string $userId): object {
				return $this->byToken[$token] ?? throw new RuntimeException('not found');
			}
		};
		$participantService = new class ($writeHit) {
			public function __construct(private \Closure $writeHit) {}
			public function getParticipant(object $room, ?string $userId, mixed $session = null): object {
				if ($session !== false) { ($this->writeHit)(); }
				$writeHit = $this->writeHit;
				$attendee = new class ($room->isFederatedConversation(), $writeHit) {
					public function __construct(private bool $fed, private \Closure $writeHit) {}
					public function getUnreadMessages(): int { return $this->fed ? 2 : 0; }
					public function getLastReadMessage(): int { return 10; }
					public function getParticipantType(): int { return 3; }
					public function isArchived(): bool { return false; }
					public function setLastReadMessage(int $id): void { ($this->writeHit)(); }
				};
				return new class ($attendee) {
					public function __construct(private object $attendee) {}
					public function getPermissions(): int { return 128; }
					public function getAttendee(): object { return $this->attendee; }
				};
			}
			public function updateLastReadMessage(object $participant, int $id): void { ($this->writeHit)(); }
		};
		$chatManager = new class ($commentsByToken, $writeHit) {
			public function __construct(private array $comments, private \Closure $writeHit) {}
			public function getUnreadCount(object $room, int $marker): int {
				return count($this->comments[$room->getToken()] ?? []);
			}
			public function waitForNewMessages(object $room, int $offset, int $limit, int $timeout, ?IUser $user, bool $includeLastKnown, bool $markNotificationsAsRead = true, int $threadId = 0): array {
				if ($markNotificationsAsRead && $user !== null) { ($this->writeHit)(); }
				return array_slice($this->comments[$room->getToken()] ?? [], 0, $limit);
			}
			public function markAsRead(): void { ($this->writeHit)(); }
		};

		$services = $this->createMock(TalkServices::class);
		$services->expects($this->never())->method('roomService');
		$services->method('manager')->willReturn($manager);
		$services->method('participantService')->willReturn($participantService);
		$services->method('chatManager')->willReturn($chatManager);
		$services->method('unreadMarkers')->willReturn(['unreadMigration' => -1, 'unreadFirstMessage' => -2]);
		$services->method('conversationConstants')->willReturn([
			'chatPermission' => 128, 'lobbyIgnorePermission' => 8, 'readOnly' => 1,
			'changelogType' => 4, 'lobbyNone' => 0, 'actorUsers' => 'users', 'groupType' => 2,
		]);

		$config = new InMemoryConfig();
		$config->system['secret'] = 'myday-talk-secret';
		$state = new PlanState($config->mock($this));
		$views = new UnreadRoomView($users, 1);
		$counter = new UnreadCounter($users);
		$candidates = new NativeRoomCandidates($services);
		$unreadConv = new UnreadConversations($services, $views, $counter, new UnreadCursor($state), FileRoomReferences::inactive($this), $candidates);
		$resolver = new ConversationResolver($services, $views, FileRoomGates::inactive($this));
		$reader = new ConversationReader($services, $resolver, new ActorNames($users), OutputReferenceFilters::inactive($this), $counter, $views, FileRoomReferences::inactive($this), $candidates);
		$unreadMsg = new UnreadMessages($services, $resolver, $reader, $counter, new MessageCursor($state));

		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willReturn($granted);
		$policy->method('grantedAny')->willReturn($granted);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$access = new ToolAccess($policy, $apps, $users, null, new CapabilityRegistry([], new NullLogger()));

		return new TalkMyDay($access, $unreadConv, $unreadMsg, $users);
	}

	private function room(string $token, string $name, int $activity, bool $federated = false): object {
		return new class ($token, $name, $activity, $federated) {
			public function __construct(
				private string $token,
				private string $name,
				private int $activity,
				private bool $federated,
			) {}
			public function getToken(): string { return $this->token; }
			public function getDisplayName(): string { return $this->name; }
			public function getId(): int { return 1; }
			public function getType(): int { return 2; }
			public function getObjectType(): string { return ''; }
			public function getObjectId(): string { return ''; }
			public function isFederatedConversation(): bool { return $this->federated; }
			public function getLastMessageId(): int { return 999; }
			public function getLobbyState(): int { return 0; }
			public function getLobbyTimer(): ?DateTimeImmutable { return null; }
			public function getLastActivity(): DateTimeImmutable { return new DateTimeImmutable('@' . $this->activity); }
		};
	}

	private function comment(int $id, string $actorId, string $text): IComment {
		$comment = $this->createMock(IComment::class);
		$comment->method('getId')->willReturn((string)$id);
		$comment->method('getMessage')->willReturn($text);
		$comment->method('getVerb')->willReturn('comment');
		$comment->method('getActorId')->willReturn($actorId);
		$comment->method('getActorType')->willReturn('users');
		$comment->method('getParentId')->willReturn('0');
		$comment->method('getCreationDateTime')->willReturn(new DateTime('2026-12-12 09:00:00'));
		return $comment;
	}
}
