<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Talk;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCA\Mcp\Tests\Integration\Fixtures;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * talk_resolve_file_conversation over the real Talk of the cell (24.0.6 on Nextcloud 34, 25.0.6 on 35).
 *
 * Alice owns a file and shares it with Bob. Setup creates the file room the way Talk's own Files integration does
 * (RoomService::createConversation, public, without owner, bound to the file) and, for the participant case, adds Bob
 * as an attendee. The tool runs in the web server, another process, so the proof that the lookup writes nothing is the
 * database: the number of rooms bound to the file, the room row, the attendees, Bob's sessions, the chat messages and
 * Bob's notifications are identical around the call.
 */
final class FileConversationLookupTest extends IntegrationTestCase {
	/** @var array<string, array<string, bool>> grants of the run, restored afterwards: uid => "module.operation" => allowed */
	private array $grants = [];

	/** @var list<IShare> shares made by the run */
	private array $shares = [];

	/** The file shared with Bob. */
	private File $file;

	/** Path of the file in Bob's tree. */
	private string $bobPath;

	/** @return void Talk on, Bob's talk.read and files.read granted, a fresh file of Alice shared with Bob */
	protected function setUp(): void {
		parent::setUp();
		if (!AppEnablement::forAnyone(Server::get(IAppManager::class), 'spreed')) {
			$this->markTestSkipped('The Talk app is not enabled in this cell; see provision.log in its artifact');
		}
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		foreach ([Fixtures::ALICE, Fixtures::BOB] as $uid) {
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
			foreach ([['talk', 'read'], ['files', 'read']] as [$module, $operation]) {
				$this->grants[$uid]["$module.$operation"] = $policy->granted($uid, $module, $operation);
				$policy->setGrant($uid, $module, $operation, true);
			}
		}
		$name = 'mcp-tk1-' . bin2hex(random_bytes(4)) . '.md';
		$this->file = Server::get(IRootFolder::class)->getUserFolder(Fixtures::ALICE)->newFile($name, 'file conversation');
		$shares = Server::get(IShareManager::class);
		$share = $shares->newShare();
		$share->setNode($this->file)->setShareType(IShare::TYPE_USER)->setSharedWith(Fixtures::BOB)->setSharedBy(Fixtures::ALICE)
			->setPermissions(\OCP\Constants::PERMISSION_READ);
		$this->shares[] = $shares->createShare($share);
		$this->bobPath = '/' . $name;
	}

	/** @return void grants restored and the run's shares removed; the files stay in the disposable cell */
	protected function tearDown(): void {
		$policy = Server::get(GrantPolicy::class);
		foreach ($this->grants as $uid => $grants) {
			foreach ($grants as $key => $allowed) {
				[$module, $operation] = explode('.', $key);
				$policy->setGrant($uid, $module, $operation, $allowed);
			}
		}
		foreach ($this->shares as $share) {
			Server::get(IShareManager::class)->deleteShare($share);
		}
		parent::tearDown();
	}

	/** @return void without a room the answer is none, and no room is created for the file */
	public function testAFileWithoutRoomAnswersNoneAndCreatesNothing(): void {
		$reply = $this->unchanged(null, fn () => $this->resolve());

		$this->assertSame('none', $reply->json()['status'] ?? null, $reply->describe());
		$this->assertNull($reply->json()['conversation'] ?? 'missing', $reply->describe());
		$this->assertSame((int)$this->file->getId(), $reply->json()['file']['fileId'] ?? null, $reply->describe());
		$this->assertSame(0, $this->roomsOfFile());
	}

	/** @return void a room Bob does not take part in is the same answer, without its token */
	public function testARoomWithoutParticipationAnswersNoneWithoutToken(): void {
		$token = $this->fileRoom(false);

		$reply = $this->unchanged($token, fn () => $this->resolve());

		$this->assertSame('none', $reply->json()['status'] ?? null, $reply->describe());
		$this->assertStringNotContainsString($token, $reply->raw);
	}

	/** @return void a participant gets the room of the file, and the read leaves every row as it was */
	public function testAParticipantGetsTheConversation(): void {
		$token = $this->fileRoom(true);

		$reply = $this->unchanged($token, fn () => $this->resolve());

		$body = $reply->json();
		$this->assertSame('found', $body['status'] ?? null, $reply->describe());
		$this->assertSame($token, $body['conversation']['token'] ?? null, $reply->describe());
		$this->assertTrue($body['conversation']['access']['read'] ?? false, $reply->describe());
		$this->assertStringContainsString($token, (string)($body['conversation']['link'] ?? ''), $reply->describe());
	}

	/** @return void Bob's conversation list names the file of the file room, and listing writes nothing either */
	public function testTheListingNamesTheFile(): void {
		$token = $this->fileRoom(true);

		$reply = $this->unchanged($token, fn () => $this->bob()->tool('talk_list_conversations'));

		$this->assertTrue($reply->ok(), $reply->describe());
		$rooms = array_column($reply->json()['conversations'] ?? [], null, 'token');
		$this->assertSame((int)$this->file->getId(), $rooms[$token]['file']['fileId'] ?? null, $reply->describe());
		$this->assertSame($this->bobPath, $rooms[$token]['file']['path'] ?? null, $reply->describe());
	}

	/** @return \OCA\Mcp\Tests\Integration\Support\ToolReply Bob's lookup of the shared file */
	private function resolve(): \OCA\Mcp\Tests\Integration\Support\ToolReply {
		$reply = $this->bob()->tool('talk_resolve_file_conversation', ['path' => $this->bobPath]);
		$this->assertTrue($reply->ok(), $reply->describe());
		return $reply;
	}

	/**
	 * The file room as Talk's Files integration creates it, with Bob as an attendee when asked.
	 *
	 * @param bool $withBob whether Bob takes part in the room
	 * @return string the room token
	 */
	private function fileRoom(bool $withBob): string {
		$room = Server::get(\OCA\Talk\Service\RoomService::class)->createConversation(
			\OCA\Talk\Room::TYPE_PUBLIC, $this->file->getName(), null, \OCA\Talk\Room::OBJECT_TYPE_FILE, (string)$this->file->getId(),
		);
		if ($withBob) {
			Server::get(\OCA\Talk\Service\ParticipantService::class)->addUsers($room, [[
				'actorType' => \OCA\Talk\Model\Attendee::ACTOR_USERS,
				'actorId' => Fixtures::BOB,
				'displayName' => Fixtures::BOB,
			]]);
		}
		return $room->getToken();
	}

	/**
	 * Runs the call and proves in the database that it changed nothing of the file's rooms or of Bob.
	 *
	 * @param string|null $token the file room, when there is one
	 * @param callable(): \OCA\Mcp\Tests\Integration\Support\ToolReply $call the tool call
	 * @return \OCA\Mcp\Tests\Integration\Support\ToolReply its reply
	 */
	private function unchanged(?string $token, callable $call): \OCA\Mcp\Tests\Integration\Support\ToolReply {
		$before = $this->state($token);
		$reply = $call();
		$this->assertSame($before, $this->state($token));
		return $reply;
	}

	/**
	 * @param string|null $token the file room, when there is one
	 * @return array<string, mixed> rooms of the file, the room row, its attendees and messages, Bob's sessions and notifications
	 */
	private function state(?string $token): array {
		$state = ['rooms' => $this->roomsOfFile(), 'sessions' => $this->count('talk_sessions', 's', static function (IQueryBuilder $q): void {
			$q->innerJoin('s', 'talk_attendees', 'a', 'a.id = s.attendee_id')
				->where($q->expr()->eq('a.actor_type', $q->createNamedParameter('users')))
				->andWhere($q->expr()->eq('a.actor_id', $q->createNamedParameter(Fixtures::BOB)));
		})];
		if ($token !== null) {
			$room = $this->official()->getQueryBuilder();
			$room->select('*')->from('talk_rooms')->where($room->expr()->eq('token', $room->createNamedParameter($token)));
			$result = $room->executeQuery();
			$state['room'] = array_map(static fn ($value): ?string => $value === null ? null : (string)$value, (array)$result->fetch());
			$result->closeCursor();
			$id = (int)$state['room']['id'];
			$attendees = $this->official()->getQueryBuilder();
			$attendees->select('*')->from('talk_attendees')->where($attendees->expr()->eq('room_id', $attendees->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->orderBy('id');
			$result = $attendees->executeQuery();
			$state['attendees'] = $result->fetchAll();
			$result->closeCursor();
			$state['messages'] = $this->count('comments', 'c', static function (IQueryBuilder $q) use ($id): void {
				$q->where($q->expr()->eq('c.object_type', $q->createNamedParameter('chat')))
					->andWhere($q->expr()->eq('c.object_id', $q->createNamedParameter((string)$id)));
			});
		}
		if ($this->official()->tableExists('notifications')) {
			$state['notifications'] = $this->count('notifications', 'n', static function (IQueryBuilder $q): void {
				$q->where($q->expr()->eq('n.user', $q->createNamedParameter(Fixtures::BOB)));
			});
		}
		return $state;
	}

	/** @return int rooms bound to the file */
	private function roomsOfFile(): int {
		return $this->count('talk_rooms', 'r', function (IQueryBuilder $q): void {
			$q->where($q->expr()->eq('r.object_type', $q->createNamedParameter('file')))
				->andWhere($q->expr()->eq('r.object_id', $q->createNamedParameter((string)$this->file->getId())));
		});
	}

	/**
	 * @param string $table table to count
	 * @param string $alias its alias
	 * @param callable(IQueryBuilder): void $where the conditions
	 * @return int matching rows
	 */
	private function count(string $table, string $alias, callable $where): int {
		$query = $this->official()->getQueryBuilder();
		$query->select($query->func()->count('*', 'n'))->from($table, $alias);
		$where($query);
		$result = $query->executeQuery();
		$value = (int)$result->fetchOne();
		$result->closeCursor();
		return $value;
	}

	/** @return McpClient Bob over HTTP */
	private function bob(): McpClient {
		return new McpClient(LoginFactory::basic(Fixtures::BOB));
	}
}
