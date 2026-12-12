<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Integration;

use OCA\Mcp\Modules\Talk\Checking\ConversationScope;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Native candidate keys with limits applied before room hydration and before comment projection. */
final class TalkMyDayQuery {
	public function __construct(
		private IDBConnection $db,
		private TalkServices $services,
		private ConversationScope $scope,
	) {}

	/** @return array{rooms:list<object>, partial:bool} native participant rooms in recent-activity order */
	public function rooms(string $userId, int $limit): array {
		$scope = $this->scope->items($userId);
		if ($scope === []) {
			return ['rooms' => [], 'partial' => false];
		}
		$manager = $this->services->manager($userId);
		$query = $this->db->getQueryBuilder();
		$query->select('r.token')->from('talk_rooms', 'r')
			->innerJoin('r', 'talk_attendees', 'a', $query->expr()->eq('a.room_id', 'r.id'))
			->where($query->expr()->eq('a.actor_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->eq('a.actor_type', $query->createNamedParameter('users')))
			->andWhere($query->expr()->isNotNull('r.token'))
			->orderBy($query->createFunction('CASE WHEN r.last_activity IS NULL THEN 1 ELSE 0 END'), 'ASC')
			->addOrderBy('r.last_activity', 'DESC')
			->addOrderBy('r.token', 'ASC')
			->setMaxResults($limit + 1);
		if ($scope !== null) {
			$query->andWhere($query->expr()->in('r.token', $query->createNamedParameter($scope, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		$tokens = $this->keys($query);
		$selected = array_slice($tokens, 0, $limit);
		if ($selected === []) {
			return ['rooms' => [], 'partial' => false];
		}
		$byToken = [];
		foreach ($manager->getRoomsForActor('users', $userId, [], false, $selected) as $room) {
			$token = (string)$room->getToken();
			if ($scope === null || in_array($token, $scope, true)) {
				$byToken[$token] = $room;
			}
		}
		$rooms = [];
		foreach ($selected as $token) {
			if (isset($byToken[$token])) {
				$rooms[] = $byToken[$token];
			}
		}
		return ['rooms' => $rooms, 'partial' => count($tokens) > $limit || count($rooms) !== count($selected)];
	}

	/** @return list<string> Newest local chat comments beyond Talk's unread marker, in descending timestamp/ID order. */
	public function commentIds(string $roomId, int $marker, int $limit): array {
		$query = $this->db->getQueryBuilder();
		$query->select('id')->from('comments')
			->where($query->expr()->eq('object_type', $query->createNamedParameter('chat')))
			->andWhere($query->expr()->eq('object_id', $query->createNamedParameter($roomId)))
			->andWhere($query->expr()->gt('id', $query->createNamedParameter($marker, IQueryBuilder::PARAM_INT)))
			->orderBy('creation_timestamp', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->keys($query);
	}

	/** @return list<string> */
	private function keys(IQueryBuilder $query): array {
		$result = $query->executeQuery();
		try {
			$keys = [];
			while (($key = $result->fetchOne()) !== false) {
				$keys[] = (string)$key;
			}
			return $keys;
		} finally {
			$result->closeCursor();
		}
	}
}
