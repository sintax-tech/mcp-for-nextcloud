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
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Server;

/**
 * talk_join_file_conversation over the real Talk of the cell (24.0.6 on Nextcloud 34, 25.0.6 on 35).
 *
 * Alice's file is shared with Bob and its room holds Alice and her message. The plan leaves Bob's whole Talk state as
 * it was; the confirmation makes Bob a lasting participant (Participant::USER, 3) through Talk's Files listener, with
 * every earlier message read, Talk's "user added" message, no session left once MCP leaves, and the token in the
 * answer; a second confirmation is refused. A share revoked after the plan, a file without a room and a missing
 * talk.file.initialize grant join nothing, and a call someone is still active in is not ended by the leave.
 */
final class FileConversationJoinTest extends IntegrationTestCase {
	use FileChatScene;

	/** The tool under test. */
	private const TOOL = 'talk_join_file_conversation';

	/** Raw policy cells the run changes, written back afterwards. */
	private ?PolicyCellSnapshot $policy = null;

	/** Folder of Alice holding the run's files. */
	private Folder $folder;

	/** @return void Talk on, admission, files.read and talk.file.initialize for Alice and Bob, a fresh folder */
	protected function setUp(): void {
		parent::setUp();
		if (!AppEnablement::forAnyone(Server::get(IAppManager::class), 'spreed')) {
			$this->markTestSkipped('The Talk app is not enabled in this cell; see provision.log in its artifact');
		}
		$grants = [['files', 'read'], ['talk', 'file.initialize']];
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
		$this->folder = Server::get(IRootFolder::class)->getUserFolder(Fixtures::ALICE)->newFolder('mcp-tk3b-' . bin2hex(random_bytes(4)));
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

	/** @return void the plan changes nothing; the confirmation makes Bob a lasting participant the way Files does */
	public function testThePlanChangesNothingAndTheConfirmationJoinsAsALastingParticipant(): void {
		$file = $this->folder->newFile('join.md', 'join');
		$this->share($file);
		$room = $this->roomWithMessage($file);
		$token = $room->getToken();
		$bob = $this->client(Fixtures::BOB);
		$state = new FileConversationState($this->official(), Fixtures::BOB);
		$before = $state->read((int)$file->getId(), $token);
		$lastMessage = (string)max(array_column($before['messages'], 'id'));

		$plan = $bob->tool(self::TOOL, ['path' => '/join.md']);
		$this->assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$this->assertStringNotContainsString($token, $plan->raw, 'no token before Bob takes part');
		$this->assertSame($before, $state->read((int)$file->getId(), $token), 'the plan changes nothing of Bob');

		$joined = $bob->write(self::TOOL, ['path' => '/join.md']);
		$this->assertTrue($joined->ok(), $joined->describe());
		$this->assertSame(['status' => 'joined', 'conversation' => ['token' => $token, 'participant' => true], 'session' => 'closed'],
			array_intersect_key((array)$joined->json(), array_flip(['status', 'conversation', 'session'])), $joined->describe());

		$after = $state->read((int)$file->getId(), $token);
		$attendees = array_values(array_filter($after['attendees'], static fn (array $row): bool => $row['actor_type'] === 'users' && $row['actor_id'] === Fixtures::BOB));
		$this->assertCount(1, $attendees, 'Bob is an attendee');
		$this->assertSame('3', $attendees[0]['participant_type'], 'a lasting participant, as the Files listener adds it');
		$this->assertSame($lastMessage, $attendees[0]['last_read_message'], 'every earlier message is read');
		$this->assertSame([], array_values(array_filter($after['sessions'], static fn (array $row): bool => $row['attendee_id'] === $attendees[0]['id'])), 'no session is left');
		$new = array_values(array_filter($after['messages'], static fn (array $row): bool => (int)$row['id'] > (int)$lastMessage));
		$this->assertSame(['system'], array_column($new, 'verb'), 'Talk posts one system message');
		$this->assertSame('user_added', json_decode((string)$new[0]['message'], true)['message'] ?? null);

		$again = $bob->write(self::TOOL, ['path' => '/join.md']);
		$this->assertStringContainsString('you already take part in the conversation of this file', $again->raw, $again->describe());
		$this->assertSame($after, $state->read((int)$file->getId(), $token), 'a second confirmation changes nothing');
	}

	/** @return void after a valid plan, revoking Bob's share refuses the confirmation like a missing file */
	public function testARevokedShareBetweenPlanAndConfirmationRefuses(): void {
		$file = $this->folder->newFile('revoked.md', 'revoked');
		$share = $this->share($file);
		$token = $this->roomWithMessage($file)->getToken();
		$bob = $this->client(Fixtures::BOB);
		$plan = $bob->tool(self::TOOL, ['path' => '/revoked.md']);
		$this->assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$state = new FileConversationState($this->official(), Fixtures::BOB);
		$before = $state->read((int)$file->getId(), $token);

		$this->revoke($share);

		$refused = $bob->write(self::TOOL, ['path' => '/revoked.md']);
		$this->assertStringContainsString('file not found or not accessible', $refused->raw, $refused->describe());
		$this->assertSame($before, $state->read((int)$file->getId(), $token), 'nothing joined');
	}

	/** @return void a shared file without a room is refused, and no room appears */
	public function testAFileWithoutARoomIsRefused(): void {
		$file = $this->folder->newFile('noroom.md', 'noroom');
		$this->share($file);
		$refused = $this->client(Fixtures::BOB)->write(self::TOOL, ['path' => '/noroom.md']);
		$this->assertStringContainsString('the file has no Talk conversation yet', $refused->raw, $refused->describe());
		$this->assertSame(0, (new FileConversationState($this->official(), Fixtures::BOB))->roomsOfFile((int)$file->getId()));
	}

	/** @return void without talk.file.initialize the tool is unknown to Bob */
	public function testWithoutTheGrantTheToolIsUnknown(): void {
		$file = $this->folder->newFile('grant.md', 'grant');
		$this->share($file);
		$token = $this->roomWithMessage($file)->getToken();
		Server::get(GrantPolicy::class)->setGrant(Fixtures::BOB, 'talk', 'file.initialize', false);
		$state = new FileConversationState($this->official(), Fixtures::BOB);
		$before = $state->read((int)$file->getId(), $token);
		$reply = $this->client(Fixtures::BOB)->write(self::TOOL, ['path' => '/grant.md']);
		$this->assertFalse($reply->ok(), $reply->describe());
		$this->assertSame('Unknown tool', $reply->body['error']['message'] ?? null, $reply->describe());
		$this->assertSame($before, $state->read((int)$file->getId(), $token));
	}

	/** @return void a call Alice is still active in survives Bob's join and the leave of MCP's session */
	public function testACallSomeoneIsActiveInIsNotEnded(): void {
		$file = $this->folder->newFile('call.md', 'call');
		$this->share($file);
		$room = $this->roomWithMessage($file);
		$this->activeCall($room);
		$call = fn (): array => $this->callState((int)$room->getId());
		$before = $call();

		$joined = $this->client(Fixtures::BOB)->write(self::TOOL, ['path' => '/call.md']);

		$this->assertTrue($joined->ok(), $joined->describe());
		$this->assertSame($before, $call(), 'the call goes on');
	}

	/**
	 * @param File $file the file
	 * @return object the room of the file as Talk's Files integration creates it, with Alice and one message of hers
	 */
	private function roomWithMessage(File $file): object {
		$room = $this->fileRoom($file, [Fixtures::ALICE]);
		$participant = Server::get(\OCA\Talk\Service\ParticipantService::class)->getParticipant($room, Fixtures::ALICE, false);
		Server::get(\OCA\Talk\Chat\ChatManager::class)->sendMessage($room, $participant, 'users', Fixtures::ALICE, 'mcp-tk3b ' . bin2hex(random_bytes(4)),
			new \DateTime('now', new \DateTimeZone('UTC')), null);
		return $room;
	}

	/**
	 * A call Alice is in now: her session in the call with a fresh ping, and the room's call flag and start set.
	 *
	 * @param object $room native room Alice takes part in
	 * @return void
	 */
	private function activeCall(object $room): void {
		$attendee = Server::get(\OCA\Talk\Service\ParticipantService::class)->getParticipant($room, Fixtures::ALICE, false)->getAttendee();
		$session = Server::get(\OCA\Talk\Service\SessionService::class)->createSessionForAttendee($attendee);
		$sessions = $this->official()->getQueryBuilder();
		$sessions->update('talk_sessions')
			->set('in_call', $sessions->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->set('last_ping', $sessions->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($sessions->expr()->eq('id', $sessions->createNamedParameter($session->getId(), IQueryBuilder::PARAM_INT)));
		$this->assertSame(1, $sessions->executeStatement());
		$rooms = $this->official()->getQueryBuilder();
		$rooms->update('talk_rooms')
			->set('call_flag', $rooms->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->set('active_since', $rooms->createNamedParameter(new \DateTime(), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($rooms->expr()->eq('id', $rooms->createNamedParameter((int)$room->getId(), IQueryBuilder::PARAM_INT)));
		$this->assertSame(1, $rooms->executeStatement());
		$this->assertSame('1', $this->callState((int)$room->getId())['call_flag'], 'the call is going on');
	}

	/**
	 * @param int $roomId the room
	 * @return array<string, string|null> its call flag and start
	 */
	private function callState(int $roomId): array {
		$query = $this->official()->getQueryBuilder();
		$query->select('call_flag', 'active_since')->from('talk_rooms')
			->where($query->expr()->eq('id', $query->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)));
		$result = $query->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return array_map(static fn ($value): ?string => $value === null ? null : (string)$value, (array)$row);
	}
}
