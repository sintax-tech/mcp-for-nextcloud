<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use DateTime;
use DateTimeImmutable;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Mcp\Modules\Calendar\Locating\SubscriptionStore;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Container\ContainerInterface;

/**
 * Reads the native subscription cache, always with the subscription calendar type; never fetches a feed. The native
 * getSubscriptionsForUser() row includes the feed URL (`source`); it is dropped at this boundary and never copied into a
 * Calendar, a result, a log or an error, because for many providers it is the credential itself (#93).
 */
final class DavSubscriptionStore implements SubscriptionStore {
	/** @param ContainerInterface $container lazy native DAV backend provider */
	public function __construct(private ContainerInterface $container) {}

	/** @return CalDavBackend native backend, resolved only on a calendar call */
	private function backend(): CalDavBackend {
		return $this->container->get(CalDavBackend::class);
	}

	/** {@inheritDoc} */
	public function subscriptionsForPrincipal(string $principalUri): array {
		$out = [];
		foreach ($this->backend()->getSubscriptionsForUser($principalUri) as $row) {
			// The feed URL can be the credential (#93): drop it before projecting the metadata the tools use.
			unset($row['source']);
			$item = [
				'id' => (int)$row['id'], 'uri' => (string)$row['uri'],
				'displayName' => (string)($row['{DAV:}displayname'] ?? $row['uri']),
				// Native lastmodified is also set on creation; it does not prove a successful refresh.
				'lastUpdated' => null,
			];
			$color = $row['{http://apple.com/ns/ical/}calendar-color'] ?? null;
			$out[] = is_string($color) ? $item + ['color' => $color] : $item;
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function eventUrisInRange(int $calendarId, DateTimeImmutable $from, DateTimeImmutable $to): array {
		$filters = [
			'name' => 'VCALENDAR', 'prop-filters' => [], 'is-not-defined' => false, 'time-range' => null,
			'comp-filters' => [[
				'name' => 'VEVENT', 'comp-filters' => [], 'prop-filters' => [], 'is-not-defined' => false,
				'time-range' => ['start' => DateTime::createFromImmutable($from), 'end' => DateTime::createFromImmutable($to)],
			]],
		];
		return array_values(array_map('strval', $this->backend()->calendarQuery($calendarId, $filters, CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION)));
	}

	/** {@inheritDoc} */
	public function objects(int $calendarId, array $uris): array {
		if ($uris === []) {
			return [];
		}
		return array_values(array_map($this->row(...), $this->backend()->getMultipleCalendarObjects($calendarId, $uris, CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION)));
	}

	/** {@inheritDoc} */
	public function object(int $calendarId, string $uri): ?array {
		$row = $this->backend()->getCalendarObject($calendarId, $uri, CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION);
		return $row ? $this->row($row) : null;
	}

	/** {@inheritDoc} */
	public function objectByUid(int $calendarId, string $uid, string $component): ?array {
		$qb = $this->container->get(IDBConnection::class)->getQueryBuilder();
		$qb->select('uri')->from('calendarobjects')
			->where($qb->expr()->eq('calendarid', $qb->createNamedParameter($calendarId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('componenttype', $qb->createNamedParameter($component)))
			->andWhere($qb->expr()->eq('calendartype', $qb->createNamedParameter(CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'));
		$result = $qb->setMaxResults(1)->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row ? $this->object($calendarId, (string)$row['uri']) : null;
	}

	/**
	 * @param array<string,mixed> $row native cache row
	 * @return array{id:int, uri:string, etag:string, data:string, deleted:bool} normalized cached object
	 */
	private function row(array $row): array {
		$data = $row['calendardata'];
		return ['id' => (int)$row['id'], 'uri' => (string)$row['uri'], 'etag' => (string)$row['etag'],
			'data' => is_resource($data) ? (string)stream_get_contents($data) : (string)$data,
			'deleted' => ($row['deleted_at'] ?? $row['{http://nextcloud.com/ns}deleted-at'] ?? null) !== null];
	}
}
