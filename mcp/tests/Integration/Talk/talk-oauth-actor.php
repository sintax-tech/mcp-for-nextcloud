<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Tests\Integration\Talk\OAuthTalkFixture;
use OCA\Talk\Model\Attendee;
use OCA\Talk\Room;
use OCA\Talk\Service\RoomService;
use OCP\Server;

require dirname(__DIR__) . '/bootstrap.php';
try {
	[, $uid, $action] = $argv;
	if (preg_match('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid) !== 1) { throw new RuntimeException('Not an owned OAuth Talk fixture actor'); }
	$in = json_decode((string)stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
	$user = Server::get(\OCP\IUserManager::class)->get($uid) ?? throw new RuntimeException('Missing Talk fixture user');
	Server::get(\OCP\IUserSession::class)->setUser($user);
	Server::get(\OCP\ISession::class)->set('user_id', $uid);
	Server::get(\OCP\App\IAppManager::class)->loadApp('spreed');
	OC_Util::setupFS($uid);
	$rooms = Server::get(RoomService::class);
	if ($action === 'seed') {
		$room = $rooms->createConversation(Room::TYPE_GROUP, 'Q3 ' . $uid . ' native control', $user);
		foreach ($in['participants'] ?? [] as $other) {
			if (preg_match('/^mcp-it-gen-[a-f0-9]{12}$/D', $other) !== 1) { throw new RuntimeException('Not an owned Talk fixture participant'); }
			Server::get(\OCA\Talk\Service\ParticipantService::class)->addUsers($room, [['actorType' => Attendee::ACTOR_USERS, 'actorId' => $other, 'displayName' => $other]], $user);
		}
		$out = ['token' => $room->getToken()];
	} elseif ($action === 'cleanup') {
		$failure = null;

		$owned = static fn (array $room): bool => str_starts_with((string)$room['name'], 'Q3 ' . $uid . ' ')
			|| ((int)$room['type'] === Room::TYPE_ONE_TO_ONE && $uid === $in['owners'][0]);
		foreach (array_filter(OAuthTalkFixture::ownedRooms($in['owners']), $owned) as $room) {
			try { $rooms->deleteRoom(Server::get(\OCA\Talk\Manager::class)->getRoomByToken($room['token'])); }
			catch (Throwable $error) {
				$failure ??= $error;
				@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Talk room cleanup] class=%s code=%s\n", $error::class, (string)$error->getCode()), FILE_APPEND);
			}
		}
		if ($failure !== null || array_filter(OAuthTalkFixture::ownedRooms($in['owners']), $owned) !== []) { throw new RuntimeException('Owned Talk cleanup failed'); }
		$out = ['cleaned' => true];
	} else { throw new RuntimeException('Unknown native Talk fixture action'); }
	echo json_encode($out, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
	fwrite(STDERR, 'class=' . $error::class . ' code=' . (int)$error->getCode());
	exit(1);
}
