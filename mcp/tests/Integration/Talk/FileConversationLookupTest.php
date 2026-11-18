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
use OCA\Mcp\Tests\Integration\Support\PolicyCellSnapshot;
use OCA\Mcp\Tests\Integration\Support\ToolReply;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Server;

/**
 * talk_resolve_file_conversation over the real Talk of the cell (24.0.6 on Nextcloud 34, 25.0.6 on 35).
 *
 * Alice owns a file and shares it with Bob. Setup creates the file room the way Talk's own Files integration does
 * and, for the participant case, adds Bob as an attendee. Bob also starts with state a lookup could disturb, asserted
 * present: a pending Talk notification of the file room (and, as a participant, a session of his in it with an old
 * ping), plus the same in an ordinary room as a control. The tool runs in the web server, another process, so the
 * proof is the database: the whole state of FileConversationState is identical before and after each call (net
 * invariance).
 */
final class FileConversationLookupTest extends IntegrationTestCase {
	use FileChatScene;

	/** Raw policy cells the run changes, written back afterwards. */
	private ?PolicyCellSnapshot $policy = null;

	/** The file shared with Bob. */
	private File $file;

	/** Path of the file in Bob's tree. */
	private string $bobPath;

	/** @return void Talk on, admission and grants for Alice and Bob, the shared file and Bob's control state */
	protected function setUp(): void {
		parent::setUp();
		if (!AppEnablement::forAnyone(Server::get(IAppManager::class), 'spreed')) {
			$this->markTestSkipped('The Talk app is not enabled in this cell; see provision.log in its artifact');
		}
		$this->policy = PolicyCellSnapshot::capture([Fixtures::ALICE, Fixtures::BOB], [['talk', 'read'], ['files', 'read']]);
		$grants = Server::get(GrantPolicy::class);
		$grants->setGlobalEnabled(true);
		foreach ([Fixtures::ALICE, Fixtures::BOB] as $uid) {
			$grants->setEligible($uid, true);
			$grants->setConnected($uid, true);
			$grants->setGrant($uid, 'talk', 'read', true);
			$grants->setGrant($uid, 'files', 'read', true);
		}
		$name = 'mcp-tk1-' . bin2hex(random_bytes(4)) . '.md';
		$this->file = Server::get(IRootFolder::class)->getUserFolder(Fixtures::ALICE)->newFile($name, 'file conversation');
		$this->share($this->file);
		$this->bobPath = '/' . $name;
		$control = Server::get(\OCA\Talk\Service\RoomService::class)->createConversation(\OCA\Talk\Room::TYPE_GROUP, 'mcp-tk1-presence-' . bin2hex(random_bytes(3)));
		Server::get(\OCA\Talk\Service\ParticipantService::class)->addUsers($control, [['actorType' => \OCA\Talk\Model\Attendee::ACTOR_USERS, 'actorId' => Fixtures::BOB, 'displayName' => Fixtures::BOB]]);
		$this->oldSession($control, Fixtures::BOB);
		$this->pendingNotification($control->getToken(), Fixtures::BOB);
	}

	/** @return void policy cells, then shares, then the parent cleanup, each one even when an earlier one fails */
	protected function tearDown(): void {
		try {
			$this->policy?->restore();
		} finally {
			try {
				$this->removeShares();
			} finally {
				parent::tearDown();
			}
		}
	}

	/** @return void without a room the answer is none, and no room is created for the file */
	public function testAFileWithoutRoomAnswersNoneAndCreatesNothing(): void {
		$body = $this->body($this->unchanged(null, fn (): ToolReply => $this->resolve()));

		$this->assertSame('none', $body['status'] ?? null);
		$this->assertArrayHasKey('conversation', $body);
		$this->assertNull($body['conversation']);
		$this->assertSame((int)$this->file->getId(), $body['file']['fileId'] ?? null);
		$this->assertSame(0, (new FileConversationState($this->official(), Fixtures::BOB))->roomsOfFile((int)$this->file->getId()));
	}

	/** @return void a room Bob does not take part in is the same answer, without its token */
	public function testARoomWithoutParticipationAnswersNoneWithoutToken(): void {
		$token = $this->lookupRoom(false);

		$reply = $this->unchanged($token, fn (): ToolReply => $this->resolve());

		$body = $this->body($reply);
		$this->assertSame('none', $body['status'] ?? null);
		$this->assertArrayHasKey('conversation', $body);
		$this->assertNull($body['conversation']);
		$this->assertStringNotContainsString($token, $reply->raw);
	}

	/** @return void a participant gets the room of the file, and the read leaves every row as it was */
	public function testAParticipantGetsTheConversation(): void {
		$token = $this->lookupRoom(true);

		$body = $this->body($this->unchanged($token, fn (): ToolReply => $this->resolve()));

		$this->assertSame('found', $body['status'] ?? null);
		$this->assertSame($token, $body['conversation']['token'] ?? null);
		$this->assertTrue($body['conversation']['access']['read'] ?? false);
		$this->assertStringContainsString($token, (string)($body['conversation']['link'] ?? ''));
	}

	/** @return void Bob's conversation list names the file of the file room, and listing writes nothing either */
	public function testTheListingNamesTheFile(): void {
		$token = $this->lookupRoom(true);

		$body = $this->body($this->unchanged($token, fn (): ToolReply => $this->client(Fixtures::BOB)->tool('talk_list_conversations')));

		$rooms = array_column($body['conversations'] ?? [], null, 'token');
		$this->assertSame((int)$this->file->getId(), $rooms[$token]['file']['fileId'] ?? null);
		$this->assertSame($this->bobPath, $rooms[$token]['file']['path'] ?? null);
	}

	/** @return ToolReply Bob's lookup of the shared file */
	private function resolve(): ToolReply {
		return $this->client(Fixtures::BOB)->tool('talk_resolve_file_conversation', ['path' => $this->bobPath]);
	}

	/**
	 * The file room with a pending notification of it for Bob, and Bob as an attendee with an old session in it when
	 * asked.
	 *
	 * @param bool $withBob whether Bob takes part in the room
	 * @return string the room token
	 */
	private function lookupRoom(bool $withBob): string {
		$room = $this->fileRoom($this->file, $withBob ? [Fixtures::BOB] : []);
		if ($withBob) {
			$this->oldSession($room, Fixtures::BOB);
		}
		$this->pendingNotification($room->getToken(), Fixtures::BOB);
		$this->assertNotSame([], (new FileConversationState($this->official(), Fixtures::BOB))->read((int)$this->file->getId(), $room->getToken())['messages'],
			'the file room starts with its conversation_created message');
		return $room->getToken();
	}

	/**
	 * Runs the call and proves that the whole state is the same after it as before it.
	 *
	 * @param string|null $token the file room, when there is one
	 * @param callable(): ToolReply $call the tool call
	 * @return ToolReply the successful reply
	 */
	private function unchanged(?string $token, callable $call): ToolReply {
		$state = new FileConversationState($this->official(), Fixtures::BOB);
		$before = $state->read((int)$this->file->getId(), $token);
		$reply = $call();
		$this->assertSame($before, $state->read((int)$this->file->getId(), $token));
		$this->assertTrue($reply->ok(), $reply->describe());
		return $reply;
	}

	/**
	 * @param ToolReply $reply a successful reply
	 * @return array<string, mixed> its decoded answer
	 */
	private function body(ToolReply $reply): array {
		$body = $reply->json();
		$this->assertIsArray($body, $reply->describe());
		return $body;
	}
}
