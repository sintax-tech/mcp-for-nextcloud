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
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCA\Mcp\Tests\Integration\Support\PolicyCellSnapshot;
use OCA\Mcp\Tests\Integration\Support\ToolReply;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Server;

/**
 * talk_read_messages and talk_reply in the conversation of a file, over the real Talk of the cell (24.0.6 on
 * Nextcloud 34, 25.0.6 on 35): Alice in the room of her own file, Bob through a file share and through a shared
 * folder. The actor starts with an old session in the file room and a pending notification of it. Reading and the
 * plan of a reply leave the actor's whole state as it was (net invariance, FileConversationState); the confirmed reply
 * posts the exact message once, authored by the actor, with exactly the one mention notification Talk itself sends and
 * no Talk activity. After a valid plan, a revoked share, a withdrawn files.read and a swapped path or token each refuse
 * the confirmed call without any message.
 */
final class FileConversationChatTest extends IntegrationTestCase {
	use FileChatScene;

	/** Raw policy cells the run changes, written back afterwards. */
	private ?PolicyCellSnapshot $policy = null;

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
				$this->removeShares();
			} finally {
				parent::tearDown();
			}
		}
	}

	/** @return void Alice reads and answers in the room of her own file */
	public function testTheOwnerReadsAndAnswersInTheRoomOfHerFile(): void {
		$file = $this->folder->newFile('own.md', 'own');
		$this->share($file);
		$this->readAndAnswer(Fixtures::ALICE, Fixtures::BOB, $file, '/' . $this->folder->getName() . '/own.md');
	}

	/** @return void Bob reads and answers in the room of a file shared with him */
	public function testAReceivedShareReadsAndAnswers(): void {
		$file = $this->folder->newFile('shared.md', 'shared');
		$this->share($file);
		$this->readAndAnswer(Fixtures::BOB, Fixtures::ALICE, $file, '/shared.md');
	}

	/** @return void Bob reads and answers in the room of a file inside a folder shared with him */
	public function testASharedFolderReadsAndAnswers(): void {
		$file = $this->folder->newFile('inside.md', 'inside');
		$this->share($this->folder);
		$this->readAndAnswer(Fixtures::BOB, Fixtures::ALICE, $file, '/' . $this->folder->getName() . '/inside.md');
	}

	/** @return void after a valid plan, revoking the share refuses the confirmed reply and the read, without any message */
	public function testARevokedShareRefusesTheConfirmedReply(): void {
		$file = $this->folder->newFile('revoked.md', 'revoked');
		$share = $this->share($file);
		$token = $this->fileRoom($file, [Fixtures::BOB])->getToken();
		$arguments = ['conversation_token' => $token, 'path' => '/revoked.md', 'message' => 'after the revocation'];
		$this->assertPlanned($this->client(Fixtures::BOB), $arguments);

		$this->revoke($share);

		$this->assertRefusedWithoutMessage([$token], fn (): array => [
			$this->client(Fixtures::BOB)->write('talk_reply', $arguments),
			$this->client(Fixtures::BOB)->tool('talk_read_messages', ['conversation_token' => $token]),
		]);
	}

	/** @return void after a valid plan, withdrawing files.read refuses the confirmed reply without any message */
	public function testAWithdrawnFilesGrantRefusesTheConfirmedReply(): void {
		$file = $this->folder->newFile('grant.md', 'grant');
		$this->share($file);
		$token = $this->fileRoom($file, [Fixtures::BOB])->getToken();
		$arguments = ['conversation_token' => $token, 'path' => '/grant.md', 'message' => 'after the grant'];
		$this->assertPlanned($this->client(Fixtures::BOB), $arguments);

		Server::get(GrantPolicy::class)->setGrant(Fixtures::BOB, 'files', 'read', false);

		$this->assertRefusedWithoutMessage([$token], fn (): array => [$this->client(Fixtures::BOB)->write('talk_reply', $arguments)]);
	}

	/** @return void after a valid plan, another file's path or another file room's token refuses, on both rooms */
	public function testASwappedPathOrTokenRefusesTheConfirmedReply(): void {
		$first = $this->folder->newFile('first.md', 'first');
		$second = $this->folder->newFile('second.md', 'second');
		$this->share($first);
		$this->share($second);
		$a = $this->fileRoom($first, [Fixtures::BOB])->getToken();
		$b = $this->fileRoom($second, [Fixtures::BOB])->getToken();
		$arguments = ['conversation_token' => $a, 'path' => '/first.md', 'message' => 'meant for the first file'];
		$this->assertPlanned($this->client(Fixtures::BOB), $arguments);

		$this->assertRefusedWithoutMessage([$a, $b], fn (): array => [
			$this->client(Fixtures::BOB)->write('talk_reply', ['path' => '/second.md'] + $arguments),
			$this->client(Fixtures::BOB)->write('talk_reply', ['conversation_token' => $b] + $arguments),
			$this->client(Fixtures::BOB)->tool('talk_read_messages', ['conversation_token' => $a, 'path' => '/second.md']),
		]);
	}

	/**
	 * The actor, with an old session in the file room and a pending notification of it, reads with path and plans a
	 * reply without changing anything, then confirms it: the exact message once, authored by the actor, with one
	 * mention notification for the other attendee and no Talk activity.
	 *
	 * @param string $actor the caller
	 * @param string $other the other attendee, mentioned by the reply
	 * @param File $file the file
	 * @param string $path the file in the actor's tree
	 * @return void
	 */
	private function readAndAnswer(string $actor, string $other, File $file, string $path): void {
		$room = $this->fileRoom($file, [$actor, $other]);
		$token = $room->getToken();
		$this->oldSession($room, $actor);
		$this->pendingNotification($token, $actor);
		$client = $this->client($actor);
		$state = new FileConversationState($this->official(), $actor);
		$message = 'mcp-tk2 ' . bin2hex(random_bytes(4)) . ' @"' . $other . '"';
		$arguments = ['conversation_token' => $token, 'path' => $path, 'message' => $message];

		$before = $state->read((int)$file->getId(), $token);
		$read = $client->tool('talk_read_messages', ['conversation_token' => $token, 'path' => $path]);
		$plan = $this->assertPlanned($client, $arguments);
		$this->assertSame($before, $state->read((int)$file->getId(), $token), 'reading and planning change nothing of the actor');
		$this->assertTrue($read->ok(), $read->describe());
		$this->assertIsArray($read->json()['messages'] ?? null, $read->describe());
		$this->assertSame($path, $plan->structured()['conversation']['file']['path'] ?? null, $plan->describe());

		$mentions = count($this->notificationsOf($other, $token, 'chat', 'mention_direct'));
		$activity = $this->spreedActivity();
		$sent = $client->write('talk_reply', $arguments);
		$this->assertTrue($sent->ok(), $sent->describe());
		$this->assertSame([$actor], $this->posted($token, $message), 'the message is posted once, by the actor');
		if ((new FileConversationState($this->official(), $other))->notifications() !== null) {
			$this->assertCount($mentions + 1, $this->notificationsOf($other, $token, 'chat', 'mention_direct'), 'one mention notification, as Talk sends it');
		}
		$this->assertSame($activity, $this->spreedActivity(), 'no Talk activity for a chat message');
	}

	/**
	 * @param McpClient $client the caller
	 * @param array<string, mixed> $arguments a reply
	 * @return ToolReply its plan, which posts nothing
	 */
	private function assertPlanned(McpClient $client, array $arguments): ToolReply {
		$before = $this->messages($arguments['conversation_token']);
		$plan = $client->tool('talk_reply', $arguments);
		$this->assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$this->assertSame($before, $this->messages($arguments['conversation_token']), 'the plan posts nothing');
		return $plan;
	}

	/**
	 * @param list<string> $tokens rooms that must keep every message
	 * @param callable(): list<ToolReply> $calls the refused calls
	 * @return void each call answers like a missing conversation, names no room and posts nothing
	 */
	private function assertRefusedWithoutMessage(array $tokens, callable $calls): void {
		$before = array_map(fn (string $token): array => $this->messages($token), $tokens);
		foreach ($calls() as $reply) {
			$this->assertStringContainsString('conversation not found or not accessible', $reply->raw, $reply->describe());
			foreach ($tokens as $token) {
				$this->assertStringNotContainsString($token, $reply->raw);
			}
		}
		$this->assertSame($before, array_map(fn (string $token): array => $this->messages($token), $tokens));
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
		return (new FileConversationState($this->official(), Fixtures::BOB))->read(0, $token)['messages'];
	}

	/** @return int|null Talk rows of the activity app, or null without it */
	private function spreedActivity(): ?int {
		if (!$this->official()->tableExists('activity')) {
			return null;
		}
		$query = $this->official()->getQueryBuilder();
		$query->select($query->func()->count('*', 'n'))->from('activity')->where($query->expr()->eq('app', $query->createNamedParameter('spreed')));
		$result = $query->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}
