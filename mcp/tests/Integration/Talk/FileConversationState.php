<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Talk;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Everything a file conversation lookup could change, read whole from the database for a before/after comparison:
 * the number of rooms bound to the file, the room row, every attendee row and every chat message of the room, every
 * Talk session and every notification of the acting account. Rows keep all their columns, values as text, ordered by their
 * primary key, so a changed last_ping, in_call, read marker or message text shows up even when the counts stay equal.
 * The comparison is net: it proves the state after a call equals the state before, not what happened in between.
 */
final class FileConversationState {
	/**
	 * @param IDBConnection $db the instance's database
	 * @param string $actor the account whose sessions and notifications are read
	 */
	public function __construct(private IDBConnection $db, private string $actor) {
	}

	/**
	 * @param int $fileId the file of the conversation
	 * @param string|null $token the file room, when there is one
	 * @return array<string, mixed> the whole state
	 */
	public function read(int $fileId, ?string $token): array {
		$state = ['roomsOfFile' => $this->roomsOfFile($fileId), 'sessions' => $this->sessions(), 'notifications' => $this->notifications()];
		if ($token !== null) {
			$room = $this->db->getQueryBuilder();
			$room->select('*')->from('talk_rooms')->where($room->expr()->eq('token', $room->createNamedParameter($token)));
			$rows = $this->all($room);
			$state['room'] = $rows;
			$id = (int)($rows[0]['id'] ?? 0);
			$attendees = $this->db->getQueryBuilder();
			$attendees->select('*')->from('talk_attendees')
				->where($attendees->expr()->eq('room_id', $attendees->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->orderBy('id');
			$state['attendees'] = $this->all($attendees);
			$messages = $this->db->getQueryBuilder();
			$messages->select('*')->from('comments')
				->where($messages->expr()->eq('object_type', $messages->createNamedParameter('chat')))
				->andWhere($messages->expr()->eq('object_id', $messages->createNamedParameter((string)$id)))->orderBy('id');
			$state['messages'] = $this->all($messages);
		}
		return $state;
	}

	/**
	 * @param int $fileId the file
	 * @return int rooms bound to the file
	 */
	public function roomsOfFile(int $fileId): int {
		$query = $this->db->getQueryBuilder();
		$query->select($query->func()->count('*', 'n'))->from('talk_rooms')
			->where($query->expr()->eq('object_type', $query->createNamedParameter('file')))
			->andWhere($query->expr()->eq('object_id', $query->createNamedParameter((string)$fileId)));
		$result = $query->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/** @return list<array<string, string|null>> every Talk session of the actor, whole, by session row id */
	public function sessions(): array {
		$query = $this->db->getQueryBuilder();
		$query->select('s.*')->from('talk_sessions', 's')
			->innerJoin('s', 'talk_attendees', 'a', 'a.id = s.attendee_id')
			->where($query->expr()->eq('a.actor_type', $query->createNamedParameter('users')))
			->andWhere($query->expr()->eq('a.actor_id', $query->createNamedParameter($this->actor)))
			->orderBy('s.id');
		return $this->all($query);
	}

	/** @return list<array<string, string|null>>|null every notification of the actor, whole, by id; null without the notifications app */
	public function notifications(): ?array {
		if (!$this->db->tableExists('notifications')) {
			return null;
		}
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from('notifications')
			->where($query->expr()->eq('user', $query->createNamedParameter($this->actor)))->orderBy('notification_id');
		return $this->all($query);
	}

	/**
	 * @param IQueryBuilder $query a select
	 * @return list<array<string, string|null>> its rows, every value as text, keys in column order
	 */
	private function all(IQueryBuilder $query): array {
		$result = $query->executeQuery();
		$rows = [];
		while (($row = $result->fetch()) !== false) {
			$rows[] = array_map(static fn ($value): ?string => $value === null ? null : (string)$value, $row);
		}
		$result->closeCursor();
		return $rows;
	}
}
