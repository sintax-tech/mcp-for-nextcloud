<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\Dav;

use DateTimeImmutable;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Bounded reads of live objects in an already admitted native calendar. */
final class CalDavDayObjects {
	public function __construct(private IDBConnection $db) {}

	/**
	 * @param Calendar $calendar already admitted calendar
	 * @param DateTimeImmutable $from inclusive start of the occurrence window
	 * @param DateTimeImmutable $to exclusive end of the occurrence window
	 * @param int $limit maximum number of candidate rows, including any lookahead
	 * @return list<array{id:int, uri:string, etag:string, data:string, deleted:bool}> indexed candidates for occurrence expansion, newest indexed starts first
	 */
	public function events(Calendar $calendar, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array {
		$query = $this->objects($calendar, 'VEVENT')
			->setMaxResults($limit);
		$query->andWhere($query->expr()->gt('lastoccurence', $query->createNamedParameter($from->getTimestamp(), IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->lt('firstoccurence', $query->createNamedParameter($to->getTimestamp(), IQueryBuilder::PARAM_INT)))
			->orderBy('firstoccurence', 'DESC')
			->addOrderBy('id', 'ASC');
		return $this->rows($query);
	}

	/**
	 * @param Calendar $calendar already admitted task list
	 * @param string $actor authenticated reader, used to narrow reads of shared lists
	 * @param int $afterId exclusive lower bound on storage IDs
	 * @param int $limit maximum number of candidate rows, including any lookahead
	 * @return list<array{id:int, uri:string, etag:string, data:string, deleted:bool}> live VTODO page ordered by storage ID
	 */
	public function tasks(Calendar $calendar, string $actor, int $afterId, int $limit): array {
		$query = $this->objects($calendar, 'VTODO')
			->setMaxResults($limit);
		$query->andWhere($query->expr()->gt('id', $query->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		if ($calendar->ownedByOther($actor)) {
			// The native DAV index records PUBLIC as 0. Older rows may lack the index value.
			// The caller still checks every VTODO component, including overrides.
			$query->andWhere($query->expr()->orX(
				$query->expr()->eq('classification', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
				$query->expr()->isNull('classification'),
			));
		}
		return $this->rows($query);
	}

	private function objects(Calendar $calendar, string $component): IQueryBuilder {
		$query = $this->db->getQueryBuilder();
		return $query->select('id', 'uri', 'etag', 'calendardata')
			->from('calendarobjects')
			->where($query->expr()->eq('calendarid', $query->createNamedParameter($calendar->id, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('calendartype', $query->createNamedParameter($calendar->subscription ? 1 : 0, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('componenttype', $query->createNamedParameter($component)))
			->andWhere($query->expr()->isNull('deleted_at'));
	}

	/** @return list<array{id:int, uri:string, etag:string, data:string, deleted:bool}> */
	private function rows(IQueryBuilder $query): array {
		$result = $query->executeQuery();
		try {
			$rows = [];
			while ($row = $result->fetch()) {
				$data = $row['calendardata'];
				$rows[] = ['id' => (int)$row['id'], 'uri' => (string)$row['uri'], 'etag' => (string)$row['etag'],
					'data' => is_resource($data) ? (string)stream_get_contents($data) : (string)$data, 'deleted' => false];
			}
			return $rows;
		} finally {
			$result->closeCursor();
		}
	}
}
