<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
[$uid, $action, $input] = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
if (!is_string($uid) || preg_match('/^mcp-it-sc-tk-[oap]-[a-f0-9]{10}$/D', $uid) !== 1) { throw new RuntimeException('Not an owned Talk actor'); }
// No cache flush or reset: one native session and filesystem view for one fixture operation, then exit.
OCP\Server::get(OCP\IUserSession::class)->setUser(OCP\Server::get(OCP\IUserManager::class)->get($uid));
OCP\Server::get(OCP\ISession::class)->set('user_id', $uid);
OC_Util::setupFS($uid);
try {
	if ($action === 'select') {
		OCP\Server::get(OCA\Mcp\Access\Policy\PolicyWriter::class)->setResourceScope(
			OCP\Server::get(OCA\Mcp\Db\PolicyStateMapper::class)->state()['revision'], 'admin', $uid, 'talk', $input['tokens']);
		$result = ['saved' => true];
	} elseif ($action === 'leave') {
		$room = OCP\Server::get(OCA\Talk\Manager::class)->getRoomByToken($input['token']);
		$participants = OCP\Server::get(OCA\Talk\Service\ParticipantService::class);
		$id = $participants->getParticipant($room, $uid, false)->getAttendee()->getId();
		$participants->removeUser($room, OCP\Server::get(OCP\IUserManager::class)->get($uid), OCA\Talk\Events\AAttendeeRemovedEvent::REASON_LEFT);
		// Independent readback: getParticipant would still return its cached object in this same native request.
		$query = OCP\Server::get(OCP\IDBConnection::class)->getQueryBuilder();
		$rows = $query->select($query->func()->count('*', 'n'))->from('talk_attendees')
			->where($query->expr()->eq('room_id', $query->createNamedParameter($room->getId(), OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('actor_type', $query->createNamedParameter(OCA\Talk\Model\Attendee::ACTOR_USERS)))
			->andWhere($query->expr()->eq('actor_id', $query->createNamedParameter($uid)))->executeQuery();
		try { $result = ['removedAttendeeId' => $id, 'remaining' => (int)$rows->fetchOne()]; } finally { $rows->closeCursor(); }
		file_put_contents('/tmp/mcp-it-observations.txt', '[Talk fixture leave] ' . json_encode($result, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
	} elseif ($action === 'file') {
		$node = OCP\Server::get(OCP\Files\IRootFolder::class)->getUserFolder($uid)->get($input['path']);
		$result = ['id' => $node->getId(), 'readable' => $node->isReadable()];
	} else { throw new InvalidArgumentException('Unknown Talk fixture action'); }
	echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
	echo json_encode(['ok' => false, 'error' => $error::class, 'code' => $error->getCode()], JSON_THROW_ON_ERROR);
	exit(1);
}
