<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use DateTimeImmutable;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Visibility\OutputReferenceFilter;
use OCA\Mcp\Mcp\Apps\{ChatAppResources, ToolUi};
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Modules\Talk\{TalkArguments, TalkModule, TalkToolCatalog};
use OCA\Mcp\Modules\Talk\Checking\ConversationScope;
use OCA\Mcp\Modules\Talk\Failures\TalkErrors;
use OCA\Mcp\Modules\Talk\Integration\{NativeRoomCandidates, TalkServices, UnreadCounter, UnreadRoomView};
use OCA\Mcp\Modules\Talk\Locating\{ConversationResolver, ScopedConversationResolver};
use OCA\Mcp\Modules\Talk\Presentation\{ActorNames, TalkText, TalkView};
use OCA\Mcp\Modules\Talk\Reading\{ConversationReader, ListUnreadHandler, MessageCursor, ReadMessagesHandler, ReadUnreadHandler, ScopedRoomCandidates, UnreadConversations, UnreadCursor, UnreadMessages};
use OCA\Mcp\Modules\Talk\Tools\{ListUnread, ReadMessages, ReadUnread};
use OCA\Mcp\Tests\Unit\Access\Visibility\OutputReferenceFilters;
use OCA\Mcp\Tests\Unit\Modules\Talk\{FileRoomGates, FileRoomReferences};
use OCP\App\IAppManager;
use OCP\Comments\IComment;
use OCP\{IConfig, IUser, IUserManager};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/** Contract of the Talk unread chat view, UP-4 neutralization and read-only preview guarantees. */
final class TalkChatContractTest extends TestCase {
	/** @return void Only talk_list_unread and talk_read_unread bind the view; talk_read_messages is an app helper only. */
	public function testReadToolsAdvertiseOnlyTheIntendedView(): void {
		$readMessages = ReadMessages::definition()->toArray();
		self::assertSame(['_meta' => ['ui' => ['visibility' => ['model', 'app']]]], ToolUi::publish($readMessages, true));
		self::assertSame([], ToolUi::publish($readMessages, false));
		foreach ([ListUnread::class, ReadUnread::class] as $type) {
			$definition = $type::definition()->toArray();
			self::assertSame(
				['ui' => ['resourceUri' => ChatAppResources::TALK_URI, 'visibility' => ['model', 'app']], 'openai/outputTemplate' => ChatAppResources::TALK_URI],
				ToolUi::publish($definition, true)['_meta'],
			);
			self::assertSame([], ToolUi::publish($definition, false));
		}
		foreach (TalkToolCatalog::TOOLS as $tool) {
			$definition = $tool::definition()->toArray();
			if (WriteGate::isWrite($definition)) {
				self::assertSame(['model'], ToolUi::publish($definition, true)['_meta']['ui']['visibility'], $definition['name']);
			}
		}
	}

	/** @return void Text fallback stays identical and legacy structuredContent keeps every text field. */
	public function testRegistryKeepsTextFallbackIdenticalAndLegacyStructuredContentComplete(): void {
		$room = new TalkContractRoom('team01', 'Equipe TI', lastActivity: 1700000100, lastMessageId: 12);
		$participant = new TalkContractParticipant(unread: 2, lastRead: 10);
		$comment = $this->comment('11', 'comment', 'Deploy pronto', 'bob', 1700000050);
		$registry = $this->registry([$room], ['team01' => $participant], ['team01' => [$comment]]);

		$listFallback = $registry->call('talk_list_unread', [], 'alice', false);
		$listView = $registry->call('talk_list_unread', [], 'alice', true);
		self::assertArrayNotHasKey('structuredContent', $listFallback);
		self::assertSame($listFallback['content'], $listView['content']);
		self::assertSame('unread', $listView['structuredContent']['talk']['mode']);
		self::assertSame('team01', $listView['structuredContent']['talk']['conversations'][0]['token']);
		self::assertArrayHasKey('conversations', $listView['structuredContent']);
		self::assertArrayHasKey('nextCursor', $listView['structuredContent']);
		$rawList = TalkView::unread($listFallback, json_decode($listFallback['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR));
		self::assertSame($listFallback, ToolUi::presentResult(ListUnread::definition()->toArray(), $rawList, false));

		$readFallback = $registry->call('talk_read_unread', ['conversation_token' => 'team01'], 'alice', false);
		$readView = $registry->call('talk_read_unread', ['conversation_token' => 'team01'], 'alice', true);
		self::assertArrayNotHasKey('structuredContent', $readFallback);
		self::assertSame($readFallback['content'], $readView['content']);
		self::assertSame('messages', $readView['structuredContent']['talk']['mode']);
		self::assertSame('team01', $readView['structuredContent']['talk']['conversation']['token']);
		self::assertSame(10, $readView['structuredContent']['talk']['lastReadMessage']);
		self::assertSame('Deploy pronto', $readView['structuredContent']['talk']['messages'][0]['text']);
		self::assertArrayHasKey('conversation', $readView['structuredContent']);
		self::assertArrayHasKey('messages', $readView['structuredContent']);
		$rawRead = TalkView::messages($readFallback, json_decode($readFallback['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR));
		self::assertSame($readFallback, ToolUi::presentResult(ReadUnread::definition()->toArray(), $rawRead, false));
	}

	/** @return void Neutralization keeps tabs, LF, ZWNJ, ZWJ, soft hyphen and initial BOM; marks disallowed Cc and Cf with U+FFFD without dropping them. */
	public function testCardAndModelTextUseTheSameNeutralization(): void {
		$tagPayload = "\u{E0041}\u{E0042}\u{E007F}";
		$keptShaping = "\u{FEFF}می\u{200C}خواهم 👨‍👩‍👧 soft\u{00AD}hyphen";
		$dirtyName = "\u{FEFF}Equipe\u{202E}TI\u{200B}a\x07b{$tagPayload}\u{FEFF}2\u{2028}ok";
		$dirtyBody = "{$keptShaping}\r\nLinha\u{2066}bidi\u{2069}\u{061C}\u{200F}\u{200B}{$tagPayload}x\x00y\u{0085}\tcom\u{FEFF}tab\u{2029}fim\rOutra\rLinha";
		$room = new TalkContractRoom('safe99', $dirtyName, lastActivity: 1700000200, lastMessageId: 5);
		$participant = new TalkContractParticipant(unread: 1, lastRead: 4);
		$comment = $this->comment('5', 'comment', $dirtyBody, 'bob', 1700000200);
		$registry = $this->registry([$room], ['safe99' => $participant], ['safe99' => [$comment]]);

		$listFallback = $registry->call('talk_list_unread', [], 'alice', false);
		$listView = $registry->call('talk_list_unread', [], 'alice', true);
		self::assertSame($listFallback['content'], $listView['content']);
		$projectedName = $listView['structuredContent']['talk']['conversations'][0]['displayName'];
		self::assertSame("\u{FEFF}Equipe\u{FFFD}TI\u{FFFD}a\u{FFFD}b\u{FFFD}2\u{FFFD}ok", $projectedName);
		self::assertSame($projectedName, json_decode($listFallback['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)['conversations'][0]['displayName']);
		self::assertStringStartsWith("\u{FEFF}", $projectedName);
		self::assertSame(1, substr_count($projectedName, "\u{FEFF}"));

		$readFallback = $registry->call('talk_read_unread', ['conversation_token' => 'safe99'], 'alice', false);
		$readView = $registry->call('talk_read_unread', ['conversation_token' => 'safe99'], 'alice', true);
		self::assertSame($readFallback['content'], $readView['content']);
		$projected = $readView['structuredContent']['talk']['messages'][0]['text'];
		self::assertSame("{$keptShaping}\nLinha\u{FFFD}bidi\u{FFFD}x\u{FFFD}y\u{FFFD}\tcom\u{FFFD}tab\u{FFFD}fim\nOutra\nLinha", $projected);
		self::assertSame($projected, json_decode($readFallback['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)['messages'][0]['text']);
		self::assertSame("\u{FEFF}Ana\u{FFFD}Silva", TalkText::line("\u{FEFF}Ana\x00Silva"));
		self::assertSame("a\u{FFFD}b", TalkText::message("a\x00b"));
		self::assertStringContainsString("\u{200C}", $projected);
		self::assertStringContainsString("\u{200D}", $projected);
		self::assertStringContainsString("\u{00AD}", $projected);
		self::assertStringStartsWith("\u{FEFF}", $projected);
		self::assertSame(1, substr_count($projected, "\u{FEFF}"));
		self::assertSame(TalkText::MAX_LINE_LENGTH + 1, mb_strlen(TalkText::line(str_repeat('a', TalkText::MAX_LINE_LENGTH + 20)), 'UTF-8'));
		self::assertSame(TalkText::MAX_MESSAGE_LENGTH + 1, mb_strlen(TalkText::message(str_repeat('b', TalkText::MAX_MESSAGE_LENGTH + 20)), 'UTF-8'));
	}

	/** @return void Scope restrictions, lobbies and attachment filters stay enforced before any view data is built. */
	public function testScopedAndLobbyBarredRoomsCannotProduceViewData(): void {
		$allowed = new TalkContractRoom('open01', 'Allowed', lastActivity: 1700000200, lastMessageId: 3);
		$outOfScope = new TalkContractRoom('priv02', 'OutOfScope', lastActivity: 1700000300, lastMessageId: 4);
		$lobby = new TalkContractRoom('wait03', 'LobbyRoom', lastActivity: 1700000400, lastMessageId: 5, lobbyState: 1, lobbyTimer: time() + 3600);
		$attachment = $this->comment('3', 'object_shared', json_encode(['message' => 'file_shared', 'parameters' => ['share' => '42']], JSON_THROW_ON_ERROR), 'bob', 1700000200);
		$filter = $this->createStub(OutputReferenceFilter::class);
		$filter->method('attachmentId')->willReturn(null);
		$registry = $this->registry(
			[$allowed, $outOfScope, $lobby],
			['open01' => new TalkContractParticipant(1, 2), 'priv02' => new TalkContractParticipant(1, 2), 'wait03' => new TalkContractParticipant(1, 2)],
			['open01' => [$attachment]],
			scopeTokens: ['open01', 'wait03'],
			references: $filter,
		);

		$list = $registry->call('talk_list_unread', [], 'alice', true);
		self::assertSame(['open01'], array_column($list['structuredContent']['talk']['conversations'], 'token'));

		foreach (['priv02', 'wait03'] as $blocked) {
			$refused = $registry->call('talk_read_unread', ['conversation_token' => $blocked], 'alice', true);
			self::assertTrue($refused['isError'] ?? false, $blocked);
			self::assertArrayNotHasKey('structuredContent', $refused, $blocked);
		}

		$unread = $registry->call('talk_read_unread', ['conversation_token' => 'open01'], 'alice', true);
		$msg = $unread['structuredContent']['talk']['messages'][0];
		self::assertNull($msg['text']);
		self::assertFalse($msg['hasAttachment']);
	}

	/** @return void talk_read_messages called by the view never advances the read marker, opens a lobby or touches notifications. */
	public function testAppPreviewReadMessagesNeverAdvancesReadMarkerOpensLobbyOrTouchesNotifications(): void {
		$room = new TalkContractRoom('team01', 'Equipe TI', lastActivity: 1700000100, lastMessageId: 12);
		$lobbyRoom = new TalkContractRoom('wait03', 'Lobby', lastActivity: 1700000100, lastMessageId: 12, lobbyState: 1, lobbyTimer: time() + 3600);
		$participant = new TalkContractParticipant(unread: 3, lastRead: 9);
		$lobbyParticipant = new TalkContractParticipant(unread: 3, lastRead: 9);
		$spy = new TalkPreviewSpy();
		$comment = $this->comment('12', 'comment', 'Última mensagem', 'bob', 1700000100);
		$registry = $this->registry(
			[$room, $lobbyRoom],
			['team01' => $participant, 'wait03' => $lobbyParticipant],
			['team01' => [$comment], 'wait03' => [$comment]],
			spy: $spy,
		);

		$preview = $registry->call('talk_read_messages', ['conversation_token' => 'team01', 'limit' => 1], 'alice', true);
		self::assertArrayNotHasKey('isError', $preview);
		self::assertArrayNotHasKey('structuredContent', $preview);
		self::assertSame([['team01', -1, 1, false]], $spy->historyCalls);
		self::assertSame([['team01', 'alice', false]], $spy->participantCalls);
		self::assertSame(0, $spy->writeCalls);
		self::assertSame(9, $participant->getAttendee()->getLastReadMessage());
		self::assertSame(3, $participant->getAttendee()->getUnreadMessages());

		$blocked = $registry->call('talk_read_messages', ['conversation_token' => 'wait03', 'limit' => 1], 'alice', true);
		self::assertTrue($blocked['isError'] ?? false);
		self::assertCount(1, $spy->historyCalls);
		self::assertSame(0, $spy->writeCalls);
	}

	/**
	 * Builds a real ToolRegistry with real Talk unread and preview handlers over strict read-only doubles.
	 *
	 * @param list<TalkContractRoom> $rooms rooms known to Talk
	 * @param array<string, TalkContractParticipant> $participants participants by room token
	 * @param array<string, list<IComment>> $comments comments by room token
	 * @param list<string>|null $scopeTokens optional Talk resource scope
	 * @param OutputReferenceFilter|null $references optional attachment filter
	 * @param TalkPreviewSpy|null $spy optional spy for native calls
	 */
	private function registry(
		array $rooms,
		array $participants,
		array $comments,
		?array $scopeTokens = null,
		?OutputReferenceFilter $references = null,
		?TalkPreviewSpy $spy = null,
	): ToolRegistry {
		$spy ??= new TalkPreviewSpy();
		$byToken = [];
		foreach ($rooms as $room) {
			$byToken[$room->getToken()] = $room;
		}
		$manager = new class($rooms, $byToken) {
			/** @param list<TalkContractRoom> $rooms @param array<string, TalkContractRoom> $byToken */
			public function __construct(private array $rooms, private array $byToken) {}
			/** @return list<TalkContractRoom> */
			public function getRoomsForUser(string $userId, array $sessionIds = [], bool $includeLastMessage = false): array {
				return $this->rooms;
			}
			public function getRoomForUserByToken(string $token, string $userId): object {
				return $this->byToken[$token] ?? throw new RuntimeException('Room not found');
			}
		};
		$participantService = new class($participants, $spy) {
			/** @param array<string, TalkContractParticipant> $participants */
			public function __construct(private array $participants, private TalkPreviewSpy $spy) {}
			public function getParticipant(object $room, string $userId, bool $lazy = false): object {
				$this->spy->participantCalls[] = [$room->getToken(), $userId, $lazy];
				if ($lazy !== false) {
					$this->spy->writeCalls++;
				}
				return $this->participants[$room->getToken()] ?? throw new RuntimeException('Not a participant');
			}
			/** @return list<string> */
			public function getParticipantUserIds(object $room): array {
				return [];
			}
		};
		$chatManager = new class($comments, $spy) {
			/** @param array<string, list<IComment>> $comments */
			public function __construct(private array $comments, private TalkPreviewSpy $spy) {}
			/** @return list<IComment> */
			public function getHistory(object $room, int $offset, int $limit, bool $includeLastKnown, int $threadId = 0): array {
				$this->spy->historyCalls[] = [$room->getToken(), $offset, $limit, $includeLastKnown];
				if ($includeLastKnown !== false) {
					$this->spy->writeCalls++;
				}
				return array_slice($this->comments[$room->getToken()] ?? [], 0, $limit);
			}
			/** @return list<IComment> */
			public function waitForNewMessages(object $room, int $lastKnown, int $limit, int $timeout, ?IUser $user, bool $markNotifications, bool $setReadMarker, int $threadId): array {
				if ($user !== null || $markNotifications || $setReadMarker) {
					$this->spy->writeCalls++;
				}
				return array_slice($this->comments[$room->getToken()] ?? [], 0, $limit);
			}
			public function getUnreadCount(object $room, int $lastRead): int {
				return count($this->comments[$room->getToken()] ?? []);
			}
			public function updateLastReadMessage(object $room, int $lastRead): void {
				$this->spy->writeCalls++;
				throw new RuntimeException('updateLastReadMessage must never be called');
			}
		};
		$roomService = new class($spy) {
			public function __construct(private TalkPreviewSpy $spy) {}
			public function validateLobbyTimer(object $room): void {
				$this->spy->writeCalls++;
				throw new RuntimeException('validateLobbyTimer must never be called');
			}
		};
		$talkServices = $this->createStub(TalkServices::class);
		$talkServices->method('manager')->willReturn($manager);
		$talkServices->method('participantService')->willReturn($participantService);
		$talkServices->method('chatManager')->willReturn($chatManager);
		$talkServices->method('roomService')->willReturn($roomService);
		$talkServices->method('unreadMarkers')->willReturn(['unreadMigration' => -1, 'unreadFirstMessage' => -2]);
		$talkServices->method('conversationConstants')->willReturn(['lobbyNone' => 0, 'lobbyIgnorePermission' => 4, 'changelogType' => 4]);

		$bob = $this->createStub(IUser::class);
		$bob->method('getDisplayName')->willReturn('Bruno');
		$alice = $this->createStub(IUser::class);
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturnMap([['alice', $alice], ['bob', $bob]]);
		$users->method('getDisplayName')->willReturnArgument(0);

		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('talk-contract-secret');
		$policy = $this->createStub(GrantPolicy::class);
		$policy->method('granted')->willReturn(true);
		$policy->method('grantedAny')->willReturn(true);
		$policy->method('scopeItems')->willReturn($scopeTokens);
		$scope = new ConversationScope($policy);

		$roomView = new UnreadRoomView($users, 1);
		$counter = new UnreadCounter($users);
		$candidates = new ScopedRoomCandidates(new NativeRoomCandidates($talkServices), $scope);
		$fileRef = FileRoomReferences::inactive($this);
		$fileGate = FileRoomGates::inactive($this);
		$resolver = new ScopedConversationResolver(new ConversationResolver($talkServices, $roomView, $fileGate), $scope);
		$reader = new ConversationReader($talkServices, $resolver, new ActorNames($users), $references ?? OutputReferenceFilters::inactive($this), $counter, $roomView, $fileRef, $candidates);
		$planState = new \OCA\Mcp\Mcp\Confirmation\PlanState($config);
		$unreadList = new UnreadConversations($talkServices, $roomView, $counter, new UnreadCursor($planState), $fileRef, $candidates);
		$unreadMessages = new UnreadMessages($talkServices, $resolver, $reader, $counter, new MessageCursor($planState));
		$arguments = new TalkArguments();
		$errors = new TalkErrors(new NullLogger());
		$binding = FileRoomGates::binding($this, $resolver);

		$tools = [
			ListUnread::class => new ListUnread(new ListUnreadHandler($unreadList, $errors)),
			ReadUnread::class => new ReadUnread(new ReadUnreadHandler($unreadMessages, $arguments, $errors)),
			ReadMessages::class => new ReadMessages(new ReadMessagesHandler($reader, $arguments, $errors, $binding)),
		];
		$container = new class($tools) implements ContainerInterface {
			/** @param array<class-string, object> $tools */
			public function __construct(private array $tools) {}
			public function get(string $id): mixed { return $this->tools[$id]; }
			public function has(string $id): bool { return isset($this->tools[$id]); }
		};
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		return new ToolRegistry([new TalkModule($container)], $policy, $apps, $users, new NullLogger());
	}

	/** Builds a comment stub for the fake Talk history. */
	private function comment(string $id, string $verb, string $message, string $actorId, int $timestamp): IComment {
		$comment = $this->createStub(IComment::class);
		$comment->method('getId')->willReturn($id);
		$comment->method('getVerb')->willReturn($verb);
		$comment->method('getMessage')->willReturn($message);
		$comment->method('getActorType')->willReturn('users');
		$comment->method('getActorId')->willReturn($actorId);
		$comment->method('getParentId')->willReturn('0');
		$comment->method('getCreationDateTime')->willReturn(new DateTimeImmutable('@' . $timestamp));
		return $comment;
	}
}

/** Records native read calls and fails on any write attempt. */
final class TalkPreviewSpy {
	/** @var list<array{0: string, 1: int, 2: int, 3: bool}> */
	public array $historyCalls = [];
	/** @var list<array{0: string, 1: string, 2: bool}> */
	public array $participantCalls = [];
	public int $writeCalls = 0;
}

/** Minimal room double for Talk chat contract tests. */
final class TalkContractRoom {
	public function __construct(
		private string $token,
		public string $name,
		private int $type = 2,
		private ?int $lastActivity = 0,
		private int $lastMessageId = 1,
		private int $lobbyState = 0,
		private ?int $lobbyTimer = null,
	) {}
	public function getToken(): string { return $this->token; }
	public function getType(): int { return $this->type; }
	public function getObjectType(): string { return ''; }
	public function getObjectId(): string { return ''; }
	public function getLobbyState(): int { return $this->lobbyState; }
	public function getLobbyTimer(): ?DateTimeImmutable { return $this->lobbyTimer === null ? null : new DateTimeImmutable('@' . $this->lobbyTimer); }
	public function getLastActivity(): ?DateTimeImmutable { return $this->lastActivity === null ? null : new DateTimeImmutable('@' . $this->lastActivity); }
	public function isFederatedConversation(): bool { return false; }
	public function getLastMessageId(): int { return $this->lastMessageId; }
	public function setLobby(int $state, ?DateTimeImmutable $timer = null): void { throw new RuntimeException('setLobby forbidden'); }
	public function getDisplayName(string $userId, bool $withFallback = true): string { throw new RuntimeException('getDisplayName forbidden'); }
}

/** Minimal participant double whose attendee rejects any marker mutation. */
final class TalkContractParticipant {
	private object $attendee;
	public function __construct(int $unread = 1, int $lastRead = 0) {
		$this->attendee = new class($unread, $lastRead) {
			public function __construct(private int $unread, private int $lastRead) {}
			public function getUnreadMessages(): int { return $this->unread; }
			public function getLastReadMessage(): int { return $this->lastRead; }
			public function getParticipantType(): int { return 3; }
			public function isArchived(): bool { return false; }
			public function setLastReadMessage(int $message): void { throw new RuntimeException('setLastReadMessage forbidden'); }
			public function setUnreadMessages(int $count): void { throw new RuntimeException('setUnreadMessages forbidden'); }
		};
	}
	public function getPermissions(): int { return 0; }
	public function getAttendee(): object { return $this->attendee; }
	public function markAsRead(): void { throw new RuntimeException('markAsRead forbidden'); }
}
