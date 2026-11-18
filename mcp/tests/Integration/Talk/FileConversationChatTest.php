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
use OCA\Mcp\Tests\Integration\Support\PolicyCellSnapshot;
use OCA\Mcp\Tests\Integration\Support\ToolReply;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * talk_read_messages and talk_reply in the conversation of a file, over the real Talk of the cell (24.0.6 on
 * Nextcloud 34, 25.0.6 on 35): Alice in the room of her own file, Bob through a file share and through a shared
 * folder. Reading leaves the whole state as it was (net invariance, FileConversationState); a confirmed reply posts
 * the exact message once, authored by the caller, and its plan names the file. A revoked share closes the chat by
 * token, and a path of another file is refused for the same token, both without any message.
 */
final class FileConversationChatTest extends IntegrationTestCase {
	/** Raw policy cells the run changes, written back afterwards. */
	private ?PolicyCellSnapshot $policy = null;

	/** @var list<IShare> shares made by the run that are still in place */
	private array $shares = [];

	/** Folder of Alice holding the run's files. */
	private Folder $folder;

	/** @return void Talk on, admission and talk.read, talk.reply and files.read for Alice and Bob, a fresh folder */
	protected function setUp(): void {
		parent::setUp();
		if (!AppEnablement::forAnyone(Server::get(IAppManager::class), 'spreed')) {
			$this->markTestSkipped('The Talk app is not enabled in this cell; see provision.log in its artifact');
		}
		$grants = [['talk', 'read'], ['talk', 'reply'], ['files', 'read']];
		$this->policy = PolicyCellSnapshot::capture([Fixtures::ALICE, Fixtures::BOB], $grants);
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		foreach ([Fixtures::ALICE, Fixtures::BOB] as $uid) {
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
			foreach ($grants as [$module, $operation]) {
				$policy->setGrant($uid, $module, $operation, true);
			}
		}
		$this->folder = Server::get(IRootFolder::class)->getUserFolder(Fixtures::ALICE)->newFolder('mcp-tk2-' . bin2hex(random_bytes(4)));
	}

	/** @return void policy cells, then shares, then the parent cleanup, each one even when an earlier one fails */
	protected function tearDown(): void {
		try {
			$this->policy?->restore();
		} finally {
			try {
				foreach ($this->shares as $share) {
					Server::get(IShareManager::class)->deleteShare($share);
				}
			} finally {
				parent::tearDown();
			}
		}
	}

	/** @return void Alice reads and answers in the room of her own file */
	public function testTheOwnerReadsAndAnswersInTheRoomOfHerFile(): void {
		$file = $this->folder->newFile('own.md', 'own');
		$token = $this->fileRoom($file, Fixtures::ALICE);
		$this->readAndAnswer($this->client(Fixtures::ALICE), Fixtures::ALICE, $token, $file, '/' . $this->folder->getName() . '/own.md');
	}

	/** @return void Bob reads and answers in the room of a file shared with him */
	public function testAReceivedShareReadsAndAnswers(): void {
		$file = $this->folder->newFile('shared.md', 'shared');
		$this->share($file);
		$token = $this->fileRoom($file, Fixtures::BOB);
		$this->readAndAnswer($this->client(Fixtures::BOB), Fixtures::BOB, $token, $file, '/shared.md');
	}

	/** @return void Bob reads and answers in the room of a file inside a folder shared with him */
	public function testASharedFolderReadsAndAnswers(): void {
		$file = $this->folder->newFile('inside.md', 'inside');
		$this->share($this->folder);
		$token = $this->fileRoom($file, Fixtures::BOB);
		$this->readAndAnswer($this->client(Fixtures::BOB), Fixtures::BOB, $token, $file, '/' . $this->folder->getName() . '/inside.md');
	}

	/** @return void once the share is revoked, the same token is refused for reading and answering, and nothing is posted */
	public function testARevokedShareClosesTheChat(): void {
		$file = $this->folder->newFile('revoked.md', 'revoked');
		$share = $this->share($file);
		$token = $this->fileRoom($file, Fixtures::BOB);
		$bob = $this->client(Fixtures::BOB);
		$this->assertTrue($bob->tool('talk_read_messages', ['conversation_token' => $token])->ok());
		Server::get(IShareManager::class)->deleteShare($share);
		$this->shares = [];

		$this->assertRefused($bob->tool('talk_read_messages', ['conversation_token' => $token]), $token);
		$before = $this->messages($token);
		$this->assertRefused($bob->write('talk_reply', ['conversation_token' => $token, 'message' => 'after the revocation']), $token);
		$this->assertSame($before, $this->messages($token));
	}

	/** @return void a path of another file is refused for the token of this file's room, on the plan and on the call */
	public function testAPathOfAnotherFileIsRefused(): void {
		$file = $this->folder->newFile('first.md', 'first');
		$other = $this->folder->newFile('second.md', 'second');
		$this->share($file);
		$this->share($other);
		$token = $this->fileRoom($file, Fixtures::BOB);
		$bob = $this->client(Fixtures::BOB);
		$before = $this->messages($token);

		$arguments = ['conversation_token' => $token, 'path' => '/second.md'];
		$this->assertRefused($bob->tool('talk_read_messages', $arguments), $token);
		$this->assertRefused($bob->tool('talk_reply', $arguments + ['message' => 'wrong file']), $token);
		$this->assertRefused($bob->write('talk_reply', $arguments + ['message' => 'wrong file']), $token);
		$this->assertSame($before, $this->messages($token));
	}

	/**
	 * Reads with path without changing anything, then plans and confirms one reply.
	 *
	 * @param McpClient $client the caller
	 * @param string $uid the caller's account
	 * @param string $token the file room
	 * @param File $file the file
	 * @param string $path the file in the caller's tree
	 * @return void
	 */
	private function readAndAnswer(McpClient $client, string $uid, string $token, File $file, string $path): void {
		$state = new FileConversationState($this->official());
		$before = $state->read((int)$file->getId(), $token);
		$read = $client->tool('talk_read_messages', ['conversation_token' => $token, 'path' => $path]);
		$this->assertSame($before, $state->read((int)$file->getId(), $token));
		$this->assertTrue($read->ok(), $read->describe());
		$this->assertIsArray($read->json()['messages'] ?? null, $read->describe());

		$message = 'mcp-tk2 ' . bin2hex(random_bytes(4));
		$arguments = ['conversation_token' => $token, 'path' => $path, 'message' => $message];
		$plan = $client->tool('talk_reply', $arguments);
		$this->assertSame($path, $plan->structured()['conversation']['file']['path'] ?? null, $plan->describe());
		$this->assertSame([], $this->posted($token, $message), 'the plan posts nothing');
		$sent = $client->write('talk_reply', $arguments);
		$this->assertTrue($sent->ok(), $sent->describe());
		$this->assertSame([$uid], $this->posted($token, $message), 'the message is posted once, by the caller');
	}

	/**
	 * @param Node $node file or folder of Alice to share with Bob, read only
	 * @return IShare the share
	 */
	private function share(Node $node): IShare {
		$shares = Server::get(IShareManager::class);
		$share = $shares->newShare();
		$share->setNode($node)->setShareType(IShare::TYPE_USER)->setSharedWith(Fixtures::BOB)->setSharedBy(Fixtures::ALICE)
			->setPermissions(\OCP\Constants::PERMISSION_READ);
		return $this->shares[] = $shares->createShare($share);
	}

	/**
	 * The file room as Talk's Files integration creates it, with the caller as an attendee.
	 *
	 * @param File $file the file
	 * @param string $uid the attendee
	 * @return string the room token
	 */
	private function fileRoom(File $file, string $uid): string {
		$room = Server::get(\OCA\Talk\Service\RoomService::class)->createConversation(
			\OCA\Talk\Room::TYPE_PUBLIC, $file->getName(), null, \OCA\Talk\Room::OBJECT_TYPE_FILE, (string)$file->getId(),
		);
		Server::get(\OCA\Talk\Service\ParticipantService::class)->addUsers($room, [[
			'actorType' => \OCA\Talk\Model\Attendee::ACTOR_USERS, 'actorId' => $uid, 'displayName' => $uid,
		]]);
		return $room->getToken();
	}

	/**
	 * @param string $token the room
	 * @param string $message exact text
	 * @return list<string> authors of the chat messages of the room with exactly that text, by id
	 */
	private function posted(string $token, string $message): array {
		return array_column(array_values(array_filter($this->messages($token), static fn (array $row): bool => $row['message'] === $message)), 'actor_id');
	}

	/**
	 * @param string $token the room
	 * @return list<array<string, string|null>> every chat message of the room, whole, by id
	 */
	private function messages(string $token): array {
		$room = $this->official()->getQueryBuilder();
		$room->select('id')->from('talk_rooms')->where($room->expr()->eq('token', $room->createNamedParameter($token)));
		$result = $room->executeQuery();
		$id = (string)$result->fetchOne();
		$result->closeCursor();
		$query = $this->official()->getQueryBuilder();
		$query->select('*')->from('comments')
			->where($query->expr()->eq('object_type', $query->createNamedParameter('chat')))
			->andWhere($query->expr()->eq('object_id', $query->createNamedParameter($id)))->orderBy('id');
		$result = $query->executeQuery();
		$rows = [];
		while (($row = $result->fetch()) !== false) {
			$rows[] = array_map(static fn ($value): ?string => $value === null ? null : (string)$value, $row);
		}
		$result->closeCursor();
		return $rows;
	}

	/**
	 * @param ToolReply $reply a refused call
	 * @param string $token the room, which no refusal may name
	 * @return void the conversation is answered as not found, without the token
	 */
	private function assertRefused(ToolReply $reply, string $token): void {
		$this->assertStringContainsString('conversation not found or not accessible', $reply->raw, $reply->describe());
		$this->assertStringNotContainsString($token, $reply->raw);
	}

	/**
	 * @param string $uid account
	 * @return McpClient the account over HTTP
	 */
	private function client(string $uid): McpClient {
		return new McpClient(LoginFactory::basic($uid));
	}
}
