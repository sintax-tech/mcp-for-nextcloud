<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Talk;

use InvalidArgumentException;
use OCA\Mcp\Modules\Talk\Locating\Conversation;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Presentation\Messages;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Integration\UnreadRoomView;
use OCP\IUserManager;
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ConversationResolverTest extends TestCase {
	private TalkServices&MockObject $talkServices;
	private ConversationResolver $resolver;

	protected function setUp(): void {
		parent::setUp();
		$this->talkServices = $this->createMock(TalkServices::class);
		$this->resolver = new ConversationResolver($this->talkServices, new UnreadRoomView($this->createMock(IUserManager::class), 1), \OCA\Mcp\Tests\Unit\Modules\Talk\FileRoomGates::inactive($this));
	}

	public function testMalformedTokenIsAnArgumentErrorBeforeAnyTalkCall(): void {
		$this->talkServices->expects($this->never())->method('manager');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage(Messages::invalidToken());
		$this->resolver->resolveForReading('alice', 'ABC');
	}

	public function testTokenWithUnsupportedCharactersIsAnArgumentError(): void {
		$this->talkServices->expects($this->never())->method('manager');

		$this->expectException(InvalidArgumentException::class);
		$this->resolver->resolveForReading('alice', 'token_com_underscore');
	}

	public function testReadingResolvesRoomAndParticipant(): void {
		[$room, $participant] = $this->givenRoomAndParticipant();

		$conversation = $this->resolver->resolveForReading('alice', 'abcd');

		$this->assertInstanceOf(Conversation::class, $conversation);
		$this->assertSame($room, $conversation->room);
		$this->assertSame($participant, $conversation->participant);
	}

	public function testReadingNeverMarksAnythingAsRead(): void {
		$room = $this->createMock(ResolverRoomGateway::class);
		$room->expects($this->never())->method('setReadOnly');
		$room->expects($this->never())->method('setLobbyState');
		$participant = $this->createMock(ResolverParticipantGateway::class);
		$participant->expects($this->never())->method('markAsRead');
		$this->givenServicesReturning($room, $participant);
		$this->givenConstants();

		$this->resolver->resolveForReading('alice', 'abcd');
	}

	public function testMissingConversationAndMissingMembershipAnswerTheSameWay(): void {
		$notThere = $this->givenFailingBackend()->captureForTest('abcd');

		[$room, $participant] = $this->givenRoomAndParticipant();
		$services = $this->createMock(TalkServices::class);
		$services->method('manager')->willReturn($this->givenManager($room));
		$services->method('participantService')->willReturn($this->givenParticipantServiceThatThrows());
		$notAMember = (new FailingConversationResolver($services, new UnreadRoomView($this->createMock(IUserManager::class), 1), \OCA\Mcp\Tests\Unit\Modules\Talk\FileRoomGates::inactive($this)))->captureForTest('abcd');

		// The caller must not be able to tell "no such conversation" from "you are not in it".
		$this->assertSame(Messages::conversationNotFound(), $notThere);
		$this->assertSame($notThere, $notAMember);
	}

	public function testWritingRefusesAReadOnlyConversation(): void {
		// An ordinary room (type 1) with every other condition satisfied, so the read-only flag is the only reason to refuse.
		$this->givenRoom(readOnly: 1, type: 1, federated: false, lobby: 0, permissions: 128);

		$this->expectException(ConversationAccessException::class);
		$this->expectExceptionMessage(Messages::conversationNotWritable());
		$this->resolver->resolveForWriting('alice', 'abcd');
	}

	public function testWritingRefusesAChangelog(): void {
		$this->givenRoom(readOnly: 0, type: 7, federated: false, lobby: 0, permissions: 128);

		$this->expectException(ConversationAccessException::class);
		$this->expectExceptionMessage(Messages::conversationNotWritable());
		$this->resolver->resolveForWriting('alice', 'abcd');
	}

	public function testWritingRefusesAFederatedConversation(): void {
		$this->givenRoom(readOnly: 0, type: 1, federated: true, lobby: 0, permissions: 128);

		$this->expectException(ConversationAccessException::class);
		$this->expectExceptionMessage(Messages::conversationNotWritable());
		$this->resolver->resolveForWriting('alice', 'abcd');
	}

	public function testWritingRefusesAParticipantWithoutChatPermission(): void {
		$this->givenRoom(readOnly: 0, type: 1, federated: false, lobby: 0, permissions: 0);

		$this->expectException(ConversationAccessException::class);
		$this->expectExceptionMessage(Messages::conversationNotWritable());
		$this->resolver->resolveForWriting('alice', 'abcd');
	}

	/**
	 * The chat permission is one bit among others, and Talk hands out custom permission sets: a participant
	 * holding any combination without that bit cannot write, whatever else they hold.
	 *
	 * @return array<string, array{int}>
	 */
	public static function permissionsWithoutTheChatBitProvider(): array {
		return ['custom flag only' => [1], 'lobby bypass only' => [8], 'every other bit' => [127], 'two other bits' => [1 | 8 | 64]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('permissionsWithoutTheChatBitProvider')]
	public function testWritingRefusesAnyPermissionSetWithoutTheChatBit(int $permissions): void {
		$this->givenRoom(readOnly: 0, type: 1, federated: false, lobby: 0, permissions: $permissions);

		$this->expectException(ConversationAccessException::class);
		$this->expectExceptionMessage(Messages::conversationNotWritable());
		$this->resolver->resolveForWriting('alice', 'abcd');
	}

	/** @return array<string, array{int}> */
	public static function permissionsWithTheChatBitProvider(): array {
		return ['chat bit alone' => [128], 'chat and another' => [128 | 1], 'all bits' => [255]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('permissionsWithTheChatBitProvider')]
	public function testWritingAllowsAnyPermissionSetWithTheChatBit(int $permissions): void {
		$this->givenRoom(readOnly: 0, type: 1, federated: false, lobby: 0, permissions: $permissions);

		$this->assertSame('abcd', $this->resolver->resolveForWriting('alice', 'abcd')->room->getToken());
	}

	public function testAnActiveLobbyNeedsTheBypassBitSpecificallyNotJustAnyOtherBit(): void {
		$this->givenRoom(readOnly: 0, type: 1, federated: false, lobby: 2, permissions: 255 & ~8);

		$this->expectException(ConversationAccessException::class);
		$this->resolver->resolveForWriting('alice', 'abcd');
	}

	public function testWritingRefusesAnActiveLobbyWithoutTheBypassPermission(): void {
		$this->givenRoom(readOnly: 0, type: 1, federated: false, lobby: 2, permissions: 128);

		$this->expectException(ConversationAccessException::class);
		$this->expectExceptionMessage(Messages::conversationNotWritable());
		$this->resolver->resolveForWriting('alice', 'abcd');
	}

	public function testWritingAllowsAnActiveLobbyWithTheBypassPermission(): void {
		$this->givenRoom(readOnly: 0, type: 1, federated: false, lobby: 2, permissions: 128 | 8);

		$conversation = $this->resolver->resolveForWriting('alice', 'abcd');

		$this->assertSame('abcd', $conversation->room->getToken());
	}

	public function testWritingAllowsAnOpenRoomWithChatPermission(): void {
		$this->givenRoom(readOnly: 0, type: 1, federated: false, lobby: 0, permissions: 128);

		$this->assertInstanceOf(Conversation::class, $this->resolver->resolveForWriting('alice', 'abcd'));
	}

	/**
	 * A lobby whose timer has passed is open for this answer only. Resolving, which every plan does, never calls the
	 * maintenance that would persist that opening.
	 */
	public function testResolvingForWritingTreatsAnElapsedLobbyAsOpenWithoutPersistingIt(): void {
		$room = $this->givenLobbyRoom(lobby: 2, timer: new \DateTimeImmutable('-1 minute'));
		$this->talkServices->expects($this->never())->method('roomService');

		$conversation = $this->resolver->resolveForWriting('alice', 'abcd');

		$this->assertSame($room, $conversation->room);
		$this->assertSame(2, $room->getLobbyState());
	}

	public function testWritingKeepsRefusingALobbyWhoseTimerHasNotPassed(): void {
		$this->givenLobbyRoom(lobby: 2, timer: new \DateTimeImmutable('+1 hour'));
		$this->talkServices->expects($this->never())->method('roomService');

		$this->expectException(ConversationAccessException::class);
		$this->expectExceptionMessage(Messages::conversationNotWritable());
		$this->resolver->resolveForWriting('alice', 'abcd');
	}

	public function testWritingRefusesALobbyWithoutTimer(): void {
		$this->givenLobbyRoom(lobby: 2);
		$this->talkServices->expects($this->never())->method('roomService');

		$this->expectException(ConversationAccessException::class);
		$this->expectExceptionMessage(Messages::conversationNotWritable());
		$this->resolver->resolveForWriting('alice', 'abcd');
	}

	/** No lobby, nothing to expire: the room service is not even resolved. */
	public function testWritingWithoutLobbyNeverTouchesTheLobbyTimer(): void {
		$this->givenLobbyRoom(lobby: 0);
		$this->talkServices->expects($this->never())->method('roomService');

		$this->assertSame('abcd', $this->resolver->resolveForWriting('alice', 'abcd')->room->getToken());
	}

	/**
	 * Talk serves the history (`ChatController::receiveMessages`) only under `#[RequireModeratorOrNoLobby]`: with the
	 * lobby on, a participant without the bypass cannot read it in Talk, so not through the module either.
	 */
	public function testReadingRefusesAnActiveLobbyWithoutTheBypassPermission(): void {
		$this->givenLobbyRoom(lobby: 2);

		$this->expectException(ConversationAccessException::class);
		$this->expectExceptionMessage(Messages::conversationNotFound());
		$this->resolver->resolveForReading('alice', 'abcd');
	}

	/** Moderators hold every permission bit in Talk, the bypass included; anyone holding it reads behind the lobby. */
	public function testReadingAllowsAnActiveLobbyWithTheBypassPermission(): void {
		$this->givenLobbyRoom(lobby: 2, permissions: 128 | 8);

		$this->assertSame('abcd', $this->resolver->resolveForReading('alice', 'abcd')->room->getToken());
	}

	public function testReadingTreatsAnElapsedLobbyAsOpenWithoutPersistingIt(): void {
		$room = $this->givenLobbyRoom(lobby: 2, timer: new \DateTimeImmutable('-1 minute'));
		$this->talkServices->expects($this->never())->method('roomService');

		$this->assertSame($room, $this->resolver->resolveForReading('alice', 'abcd')->room);
		$this->assertSame(2, $room->getLobbyState());
	}

	/** The name comes from the stored column; the room double has no getDisplayName, which writes in Talk. */
	public function testTheResolvedConversationCarriesTheStoredNameRead(): void {
		$this->givenLobbyRoom(lobby: 0);

		$this->assertSame('Sala', $this->resolver->resolveForWriting('alice', 'abcd')->displayName());
	}

	/** The confirmed write opens the elapsed lobby through Talk's own maintenance, as the Talk controller would. */
	public function testTheConfirmedWriteOpensAnElapsedLobbyThroughTalk(): void {
		$room = $this->givenLobbyRoom(lobby: 2, timer: new \DateTimeImmutable('-1 minute'));
		$roomService = $this->givenLobbyMaintenance();
		$conversation = $this->resolver->resolveForWriting('alice', 'abcd');

		$this->resolver->openElapsedLobby('alice', $conversation);

		$this->assertSame([$room], $roomService->validated);
		$this->assertSame(0, $room->getLobbyState());
	}

	public function testTheConfirmedWriteWithoutLobbyDoesNotAskTalk(): void {
		$this->givenLobbyRoom(lobby: 0);
		$this->talkServices->expects($this->never())->method('roomService');

		$this->resolver->openElapsedLobby('alice', $this->resolver->resolveForWriting('alice', 'abcd'));
	}

	public function testTheConfirmedWriteWithTheBypassDoesNotAskTalk(): void {
		$this->givenLobbyRoom(lobby: 2, permissions: 128 | 8);
		$this->talkServices->expects($this->never())->method('roomService');

		$this->resolver->openElapsedLobby('alice', $this->resolver->resolveForWriting('alice', 'abcd'));
	}

	/** Talk's maintenance failing is a refusal, never a write into a lobby that may still be closed. */
	public function testAFailingLobbyMaintenanceRefusesTheConfirmedWrite(): void {
		$this->givenLobbyRoom(lobby: 2, timer: new \DateTimeImmutable('-1 minute'));
		$this->talkServices->method('roomService')->willReturn(new class {
			public function validateLobbyTimer(object $room): void {
				throw new RuntimeException('database gone');
			}
		});
		$conversation = $this->resolver->resolveForWriting('alice', 'abcd');

		$this->expectException(ConversationAccessException::class);
		$this->expectExceptionMessage(Messages::conversationNotWritable());
		$this->resolver->openElapsedLobby('alice', $conversation);
	}

	/** As Talk's checkLobbyState: after the maintenance the stored state decides, not the in-memory timer. */
	public function testALobbyTalkLeavesClosedRefusesTheConfirmedWrite(): void {
		$this->givenLobbyRoom(lobby: 2, timer: new \DateTimeImmutable('-1 minute'));
		$this->talkServices->method('roomService')->willReturn(new class {
			public function validateLobbyTimer(object $room): void {
			}
		});
		$conversation = $this->resolver->resolveForWriting('alice', 'abcd');

		$this->expectException(ConversationAccessException::class);
		$this->expectExceptionMessage(Messages::conversationNotWritable());
		$this->resolver->openElapsedLobby('alice', $conversation);
	}

	/** Before Talk 24 getLobbyState() expires the timer itself, and RoomService has no validateLobbyTimer(). */
	public function testWithoutValidateLobbyTimerTheStoredStateStillDecides(): void {
		$this->givenLobbyRoom(lobby: 2, timer: new \DateTimeImmutable('-1 minute'));
		$this->talkServices->method('roomService')->willReturn(new class {
		});
		$conversation = $this->resolver->resolveForWriting('alice', 'abcd');

		$this->expectException(ConversationAccessException::class);
		$this->resolver->openElapsedLobby('alice', $conversation);
	}

	public function testUnavailableTalkStaysUnavailableThroughTheResolver(): void {
		$this->talkServices->method('manager')->willThrowException(new TalkUnavailableException());

		$this->expectException(TalkUnavailableException::class);
		$this->resolver->resolveForReading('alice', 'abcd');
	}

	/**
	 * @return array{ResolverRoomGateway&MockObject, ResolverParticipantGateway&MockObject}
	 */
	private function givenRoomAndParticipant(): array {
		$room = $this->createMock(ResolverRoomGateway::class);
		$room->method('getToken')->willReturn('abcd');
		$participant = $this->createMock(ResolverParticipantGateway::class);
		$participant->method('getPermissions')->willReturn(128);
		$this->givenServicesReturning($room, $participant);
		$this->givenConstants();

		return [$room, $participant];
	}

	/** The Talk constants the checks read, as the other helpers of this test give them. */
	private function givenConstants(): void {
		$this->talkServices->method('conversationConstants')->willReturn([
			'chatPermission' => 128,
			'lobbyIgnorePermission' => 8,
			'readOnly' => 1,
			'changelogType' => 7,
			'lobbyNone' => 0,
		]);
	}

	private function givenServicesReturning(object $room, object $participant): void {
		$this->talkServices->method('manager')->willReturn($this->givenManager($room));
		$this->talkServices->method('participantService')->willReturn($this->givenParticipantService($participant));
	}

	/**
	 * @param int $readOnly Value the room reports as read-only
	 * @param int $type Room type, where 7 is changelog
	 * @param bool $federated Whether the conversation is federated
	 * @param int $lobby Lobby state, where 0 means none
	 * @param int $permissions Participant permission bits
	 */
	private function givenRoom(int $readOnly, int $type, bool $federated, int $lobby, int $permissions): void {
		$room = $this->createMock(ResolverRoomGateway::class);
		$room->method('getToken')->willReturn('abcd');
		$room->method('getReadOnly')->willReturn($readOnly);
		$room->method('getType')->willReturn($type);
		$room->method('isFederatedConversation')->willReturn($federated);
		$room->method('getLobbyState')->willReturn($lobby);
		$participant = $this->createMock(ResolverParticipantGateway::class);
		$participant->method('getPermissions')->willReturn($permissions);
		$this->givenServicesReturning($room, $participant);

		$this->talkServices->method('conversationConstants')->willReturn([
			'chatPermission' => 128,
			'lobbyIgnorePermission' => 8,
			'readOnly' => 1,
			'changelogType' => 7,
			'lobbyNone' => 0,
		]);
	}

	/**
	 * An ordinary writable room whose lobby state can change, as Talk 24's RoomService::validateLobbyTimer() changes
	 * it, with a participant holding the chat permission but not the lobby bypass.
	 *
	 * @param int $lobby Initial lobby state, where 0 means none
	 * @param int $permissions Participant permission bits, the chat permission without the lobby bypass by default
	 */
	private function givenLobbyRoom(int $lobby, int $permissions = 128, ?\DateTimeInterface $timer = null): ResolverRoomGateway {
		$room = new class ($lobby, $timer) implements ResolverRoomGateway {
			public function __construct(private int $lobby, private ?\DateTimeInterface $timer) {}

			public function getLobbyTimer(): ?\DateTimeInterface {
				return $this->timer;
			}

			public function getObjectType(): string {
				return '';
			}

			public function getObjectId(): string {
				return '';
			}

			public string $name = 'Sala';

			public function getToken(): string {
				return 'abcd';
			}

			public function getType(): int {
				return 2;
			}

			public function getReadOnly(): int {
				return 0;
			}

			public function getLobbyState(): int {
				return $this->lobby;
			}

			public function isFederatedConversation(): bool {
				return false;
			}

			public function setReadOnly(int $readOnly): void {
			}

			public function setLobbyState(int $state): void {
				$this->lobby = $state;
			}
		};
		$participant = $this->createMock(ResolverParticipantGateway::class);
		$participant->method('getPermissions')->willReturn($permissions);
		$this->givenServicesReturning($room, $participant);
		$this->talkServices->method('conversationConstants')->willReturn([
			'chatPermission' => 128,
			'lobbyIgnorePermission' => 8,
			'readOnly' => 1,
			'changelogType' => 7,
			'lobbyNone' => 0,
		]);

		return $room;
	}

	/** Talk 24's RoomService::validateLobbyTimer(), which opens the lobby and remembers each room it opened. */
	private function givenLobbyMaintenance(): object {
		$roomService = new class {
			/** @var list<object> */
			public array $validated = [];

			public function validateLobbyTimer(object $room): void {
				$this->validated[] = $room;
				$room->setLobbyState(0);
			}
		};
		$this->talkServices->method('roomService')->willReturn($roomService);

		return $roomService;
	}

	private function givenManager(object $room): object {
		return new class ($room) {
			public function __construct(private object $room) {}

			public function getRoomForUserByToken(string $token, ?string $userId, ?string $sessionId = null): object {
				return $this->room;
			}
		};
	}

	private function givenParticipantService(object $participant): object {
		return new class ($participant) {
			public function __construct(private object $participant) {}

			public function getParticipant(object $room, string $userId, bool $lazy = false): object {
				return $this->participant;
			}
		};
	}

	private function givenParticipantServiceThatThrows(): object {
		return new class {
			public function getParticipant(object $room, string $userId, bool $lazy = false): object {
				throw new RuntimeException('Participant not found');
			}
		};
	}

	private function givenFailingBackend(): FailingConversationResolver {
		$services = $this->createMock(TalkServices::class);
		$services->method('manager')->willReturn(new class {
			public function getRoomForUserByToken(string $token, ?string $userId, ?string $sessionId = null): object {
				throw new RuntimeException('Room not found');
			}
		});
		$services->method('participantService')->willReturn($this->givenParticipantServiceThatThrows());

		return new FailingConversationResolver($services, new UnreadRoomView($this->createMock(IUserManager::class), 1), \OCA\Mcp\Tests\Unit\Modules\Talk\FileRoomGates::inactive($this));
	}
}

/**
 * The room surface the resolver touches, plus the mutating calls that reading must never make.
 */
interface ResolverRoomGateway {
	public function getToken(): string;

	public function getType(): int;

	public function getReadOnly(): int;

	public function getLobbyState(): int;

	public function isFederatedConversation(): bool;

	public function getObjectType(): string;

	public function getObjectId(): string;

	public function setReadOnly(int $readOnly): void;

	public function setLobbyState(int $state): void;
}

/** The participant surface the resolver touches, plus the read-marking call that reading must never make. */
interface ResolverParticipantGateway {
	public function getPermissions(): int;

	public function markAsRead(): void;
}

/** Exposes the failure message so the test can compare what two different refusals say. */
class FailingConversationResolver extends ConversationResolver {
	/**
	 * @param string $token Conversation token
	 * @return string The message the caller would receive
	 */
	public function captureForTest(string $token): string {
		try {
			$this->resolveForReading('alice', $token);
			throw new RuntimeException('Expected a conversation access failure.');
		} catch (ConversationAccessException $e) {
			return $e->getMessage();
		}
	}
}
