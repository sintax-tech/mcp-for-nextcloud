<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Integration\UnreadRoomView;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * The resolver every Talk tool uses applies the Files gate to a room bound to a file, on reading and on writing, by
 * token as well: talk_read_messages, talk_reply and the other room tools reach the chat of a file only while the
 * actor reaches the file, and carry that file on the resolved conversation.
 */
final class FileRoomResolutionTest extends TestCase {
	/** @var FileConversationWorld alice's tree, with every native call recorded */
	private FileConversationWorld $world;

	/** @return void alice takes part in abcd1234, the writable room of file 42 at /Projects/Proposal.docx */
	protected function setUp(): void {
		parent::setUp();
		$this->world = new FileConversationWorld($this);
		$this->world->files[42] = [['path' => '/Projects/Proposal.docx', 'visible' => true, 'readable' => true]];
	}

	/** @var list<string> Talk lookups the resolver made */
	private array $lookups = [];

	/**
	 * @param string $objectType object type of the room the token names
	 * @param bool $exists whether the token names a room
	 * @param bool $participant whether alice takes part in it
	 * @return ConversationResolver the real resolver over a Talk double and the world's Files gate
	 */
	private function resolver(string $objectType = 'file', bool $exists = true, bool $participant = true): ConversationResolver {
		$room = new class ($objectType) {
			public string $name = 'Proposal.docx';

			public function __construct(private string $objectType) {
			}

			public function getToken(): string {
				return 'abcd1234';
			}

			public function getType(): int {
				return 3;
			}

			public function getObjectType(): string {
				return $this->objectType;
			}

			public function getObjectId(): string {
				return '42';
			}

			public function getReadOnly(): int {
				return 0;
			}

			public function getLobbyState(): int {
				return 0;
			}

			public function getLobbyTimer(): ?\DateTimeInterface {
				return null;
			}

			public function isFederatedConversation(): bool {
				return false;
			}
		};
		$member = new class {
			public function getPermissions(): int {
				return 128;
			}
		};
		$talk = $this->createMock(TalkServices::class);
		$lookups = &$this->lookups;
		$talk->method('manager')->willReturn(new class ($room, $exists, $lookups) {
			public function __construct(private object $room, private bool $exists, private array &$lookups) {
			}

			public function getRoomForUserByToken(string $token, string $userId): object {
				$this->lookups[] = $token;
				return $this->exists ? $this->room : throw new \RuntimeException('RoomNotFoundException');
			}
		});
		$talk->method('participantService')->willReturn(new class ($member, $participant) {
			public function __construct(private object $participant, private bool $isParticipant) {
			}

			public function getParticipant(object $room, string $userId, bool $sessionId): object {
				return $this->isParticipant ? $this->participant : throw new \RuntimeException('ParticipantNotFoundException');
			}
		});
		$talk->method('conversationConstants')->willReturn(['chatPermission' => 128, 'lobbyIgnorePermission' => 4, 'readOnly' => 1,
			'changelogType' => 4, 'lobbyNone' => 0, 'actorUsers' => 'users', 'groupType' => 2]);
		return new ConversationResolver($talk, new UnreadRoomView($this->createMock(IUserManager::class), 1), $this->world->gate());
	}

	/** @return void a reachable file room resolves for reading and writing, carrying its file */
	public function testAReachableFileRoomCarriesItsFile(): void {
		$this->assertSame(42, $this->resolver()->resolveForReading('alice', 'abcd1234')->file?->id);
		$this->assertSame('/Projects/Proposal.docx', $this->resolver()->resolveForWriting('alice', 'abcd1234')->file?->path);
	}

	/** @return void without files.read, or once the file is no longer reached, reading and writing are refused */
	public function testAFileNoLongerReachedClosesTheChat(): void {
		$this->world->filesGranted = false;
		$this->assertRefused();
		$this->world->filesGranted = true;
		unset($this->world->files[42]);
		$this->assertRefused();
	}

	/**
	 * @return void with the Files scope unreadable, a file room, a missing token and a room without alice are the same
	 *     503, while an ordinary room alice takes part in still resolves for reading and writing (plain Talk text
	 *     needs nothing of Files)
	 */
	public function testAnUnreadableScopeOnlyStopsWhatNeedsFiles(): void {
		$failure = new \OCA\Mcp\Access\Policy\PolicyUnavailable('scope');
		$this->world->scopeFailure = $failure;
		foreach (['file room' => ['file', true, true], 'missing room' => ['file', false, true], 'room without alice' => ['file', true, false],
			'missing ordinary room' => ['', false, true], 'ordinary room without alice' => ['', true, false]] as $case => [$objectType, $exists, $participant]) {
			foreach (['resolveForReading', 'resolveForWriting'] as $method) {
				try {
					$this->resolver($objectType, $exists, $participant)->$method('alice', 'abcd1234');
					$this->fail("$case: the unreadable scope must reach the caller.");
				} catch (\OCA\Mcp\Access\Policy\PolicyUnavailable $caught) {
					$this->assertSame($failure, $caught, $case);
				}
			}
		}
		// Without files.read the file room would otherwise read as missing instead of unavailable.
		$this->world->filesGranted = false;
		foreach (['resolveForReading', 'resolveForWriting'] as $method) {
			try {
				$this->resolver()->$method('alice', 'abcd1234');
				$this->fail('file room without files.read: the unreadable scope must reach the caller.');
			} catch (\OCA\Mcp\Access\Policy\PolicyUnavailable $caught) {
				$this->assertSame($failure, $caught);
			}
		}
		$this->assertNull($this->resolver('')->resolveForReading('alice', 'abcd1234')->file);
		$this->assertSame('abcd1234', $this->resolver('')->resolveForWriting('alice', 'abcd1234')->token());
	}

	/** @return void both resolutions refuse like a conversation that does not exist */
	private function assertRefused(): void {
		foreach (['resolveForReading', 'resolveForWriting'] as $method) {
			try {
				$this->resolver()->$method('alice', 'abcd1234');
				$this->fail("$method must refuse.");
			} catch (ConversationAccessException $refusal) {
				$this->assertSame('conversation not found or not accessible', $refusal->getMessage());
			}
		}
	}
}
