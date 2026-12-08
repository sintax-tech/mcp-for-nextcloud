<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Talk;

use OCA\Mcp\Tests\Integration\Fixtures;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Node;
use OCP\Notification\IManager as INotificationManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * The scene of the file conversation integration tests: shares, file rooms created the way Talk's Files integration
 * creates them, and Talk state of an account a read or a write could disturb (an old session, a pending notification),
 * each asserted present after it is made. The rows are read back through FileConversationState.
 */
trait FileChatScene {
	/** last_ping of a prepared session, far in the past. */
	private static int $oldPing = 1000;

	/** @var list<IShare> shares made by the run that are still in place */
	private array $shares = [];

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
	 * @param IShare $share a share of the run
	 * @return void the share is removed now, not again at tear-down
	 */
	private function revoke(IShare $share): void {
		Server::get(IShareManager::class)->deleteShare($share);
		$this->shares = array_values(array_filter($this->shares, static fn (IShare $kept): bool => $kept->getId() !== $share->getId()));
	}

	/** @return void every share still in place is removed */
	private function removeShares(): void {
		foreach ($this->shares as $share) {
			Server::get(IShareManager::class)->deleteShare($share);
		}
		$this->shares = [];
	}

	/**
	 * The file room as Talk's Files integration creates it, with these accounts as attendees.
	 *
	 * @param File $file the file
	 * @param list<string> $uids attendees
	 * @return object the native room
	 */
	private function fileRoom(File $file, array $uids): object {
		$room = Server::get(\OCA\Talk\Service\RoomService::class)->createConversation(
			\OCA\Talk\Room::TYPE_PUBLIC, $file->getName(), null, \OCA\Talk\Room::OBJECT_TYPE_FILE, (string)$file->getId(),
		);
		foreach ($uids as $uid) {
			Server::get(\OCA\Talk\Service\ParticipantService::class)->addUsers($room, [[
				'actorType' => \OCA\Talk\Model\Attendee::ACTOR_USERS, 'actorId' => $uid, 'displayName' => $uid,
			]]);
		}
		return $room;
	}

	/**
	 * A session of the account in the room whose last_ping is far in the past, asserted present.
	 *
	 * @param object $room native room the account takes part in
	 * @param string $uid the account
	 * @return void
	 */
	private function oldSession(object $room, string $uid): void {
		$attendee = Server::get(\OCA\Talk\Service\ParticipantService::class)->getParticipant($room, $uid, false)->getAttendee();
		$session = Server::get(\OCA\Talk\Service\SessionService::class)->createSessionForAttendee($attendee);
		$update = $this->official()->getQueryBuilder();
		$update->update('talk_sessions')->set('last_ping', $update->createNamedParameter(self::$oldPing, IQueryBuilder::PARAM_INT))
			->where($update->expr()->eq('id', $update->createNamedParameter($session->getId(), IQueryBuilder::PARAM_INT)));
		$this->assertSame(1, $update->executeStatement());
		$sessions = array_column((new FileConversationState($this->official(), $uid))->sessions(), 'last_ping', 'attendee_id');
		$this->assertSame((string)self::$oldPing, $sessions[(string)$attendee->getId()] ?? null, "$uid has an old session in the room");
	}

	/**
	 * A pending Talk invitation of the account for the room, stored by the Notifications app's own handler (in the CLI
	 * test process notify() reaches no notification app) and asserted present with its app, user, object and subject.
	 *
	 * @param string $token room token the notification names
	 * @param string $uid the account
	 * @return void
	 */
	private function pendingNotification(string $token, string $uid): void {
		if ((new FileConversationState($this->official(), $uid))->notifications() === null) {
			return; // a cell without the notifications app has no notification to keep
		}
		$this->assertTrue(class_exists(\OCA\Notifications\Handler::class), 'the notifications table comes with its app');
		$notification = Server::get(INotificationManager::class)->createNotification();
		$notification->setApp('spreed')->setUser($uid)->setDateTime(new \DateTime())
			->setObject('room', $token)->setSubject('invitation', ['actorId' => Fixtures::ALICE]);
		Server::get(\OCA\Notifications\Handler::class)->add($notification);
		$this->assertCount(1, $this->notificationsOf($uid, $token, 'room', 'invitation'), "$uid has a pending notification of the room");
	}

	/**
	 * @param string $uid the account
	 * @param string $token the room
	 * @param string $objectType 'room' for an invitation, 'chat' for a message notification such as a mention (Talk
	 *     24.0.6/25.0.6 Chat/Notifier.php sets the chat object on the room token)
	 * @param string $subject notification subject; a direct mention is 'mention_direct' (Notifier::notifyMentionedUsers
	 *     appends the mention reason)
	 * @return list<array<string, string|null>> the account's Talk notifications of the room with that object and subject
	 */
	private function notificationsOf(string $uid, string $token, string $objectType, string $subject): array {
		return array_values(array_filter((new FileConversationState($this->official(), $uid))->notifications() ?? [],
			static fn (array $row): bool => $row['app'] === 'spreed' && $row['object_type'] === $objectType && $row['object_id'] === $token && $row['subject'] === $subject));
	}

	/**
	 * @param string $uid account
	 * @return McpClient the account over HTTP
	 */
	private function client(string $uid): McpClient {
		return new McpClient(LoginFactory::basic($uid));
	}
}
