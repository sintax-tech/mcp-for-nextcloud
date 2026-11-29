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
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Container\ContainerInterface;
use OCA\Mcp\Modules\Calendar\Locating\CalendarStore;

/**
 * Thin adapter from CalendarStore to OCA\DAV\CalDAV\CalDavBackend (nextcloud/server stable33).
 *
 * Only translates arguments and result shapes; it deliberately holds no business rule.
 * Line numbers refer to apps/dav/lib/CalDAV/CalDavBackend.php on branch stable33.
 */
class DavCalendarStore implements CalendarStore {
	/** Value of `calendarobjects.calendartype` for regular calendars (CalDavBackend::CALENDAR_TYPE_CALENDAR). */
	private const CALENDAR_TYPE_CALENDAR = 0;
	/** Value of `calendarobjects.calendartype` for subscriptions (CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION). */
	private const CALENDAR_TYPE_SUBSCRIPTION = 1;
	/** Row key of the owner principal (OCA\DAV\DAV\Sharing\Plugin::NS_OWNCLOUD). */
	private const OWNER_PRINCIPAL = '{http://owncloud.org/ns}owner-principal';
	/** Row key set only on calendars shared with the principal. */
	private const READ_ONLY = '{http://owncloud.org/ns}read-only';
	/** Row key of the trash timestamp (OCA\DAV\DAV\Sharing\Plugin::NS_NEXTCLOUD). */
	private const DELETED_AT = '{http://nextcloud.com/ns}deleted-at';
	/** Row key of the supported component set. */
	private const COMPONENTS = '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set';

	/** Backend resolved on first use, so a DAV app that fails to load only breaks calendar calls. */
	private ?CalDavBackend $backend = null;

	/**
	 * @param ContainerInterface $container server container that provides the DAV app's CalDavBackend
	 */
	public function __construct(private ContainerInterface $container) {}

	/**
	 * @return CalDavBackend the DAV app's CalDAV backend
	 * @throws \Psr\Container\ContainerExceptionInterface when the DAV app cannot provide it
	 */
	private function backend(): CalDavBackend {
		return $this->backend ??= $this->container->get(CalDavBackend::class);
	}

	/**
	 * Assumes `public function getCalendarsForUser($principalUri)` (line 320), which returns owned
	 * and shared calendars; shared rows carry the "_shared_by_<owner>" URI and the read-only flag.
	 *
	 * @param string $principalUri e.g. "principals/users/alice"
	 * @return list<array{id:int, uri:string, displayName:string, ownerPrincipal:string, readOnly:bool, components:list<string>, deleted:bool}> the calendars of the principal, owned and shared, as backend rows
	 */
	public function calendarsForPrincipal(string $principalUri): array {
		$out = [];
		foreach ($this->backend()->getCalendarsForUser($principalUri) as $row) {
			$components = $row[self::COMPONENTS] ?? null;
			$out[] = [
				'id' => (int)$row['id'],
				'uri' => (string)$row['uri'],
				'displayName' => (string)($row['{DAV:}displayname'] ?? $row['uri']),
				'ownerPrincipal' => (string)($row[self::OWNER_PRINCIPAL] ?? $row['principaluri']),
				'readOnly' => (bool)($row[self::READ_ONLY] ?? false),
				'components' => $components === null ? [] : array_values($components->getValue()),
				'deleted' => ($row[self::DELETED_AT] ?? null) !== null,
			];
		}
		return $out;
	}

	/**
	 * Assumes `public function getSubscriptionsForUser($principalUri)`, whose rows carry `id`, `uri` and the display
	 * name under `{DAV:}displayname`.
	 *
	 * @param string $principalUri e.g. "principals/users/alice"
	 * @return list<array{id:int, uri:string, displayName:string}> the subscriptions of the principal, as backend rows
	 */
	public function subscriptionsForPrincipal(string $principalUri): array {
		$out = [];
		foreach ($this->backend()->getSubscriptionsForUser($principalUri) as $row) {
			$out[] = [
				'id' => (int)$row['id'],
				'uri' => (string)$row['uri'],
				'displayName' => (string)($row['{DAV:}displayname'] ?? $row['uri']),
			];
		}
		return $out;
	}

	/**
	 * @param int $calendarId calendar id, negative for a subscription
	 * @return array{0:int, 1:int} the backend id and the calendar type it is stored under
	 */
	private static function target(int $calendarId): array {
		return $calendarId < 0 ? [-$calendarId, self::CALENDAR_TYPE_SUBSCRIPTION] : [$calendarId, self::CALENDAR_TYPE_CALENDAR];
	}

	/**
	 * Assumes `public function calendarQuery($calendarId, array $filters, $calendarType = self::CALENDAR_TYPE_CALENDAR):array`
	 * (line 1919) with the Sabre CalendarQueryParser filter shape.
	 *
	 * @param int $calendarId backend calendar id
	 * @param DateTimeImmutable $from inclusive start
	 * @param DateTimeImmutable $to exclusive end
	 * @return list<string> URIs of the event objects that overlap the window
	 */
	public function eventUrisInRange(int $calendarId, DateTimeImmutable $from, DateTimeImmutable $to): array {
		$filters = [
			'name' => 'VCALENDAR',
			'comp-filters' => [[
				'name' => 'VEVENT',
				'comp-filters' => [],
				'prop-filters' => [],
				'is-not-defined' => false,
				'time-range' => ['start' => DateTime::createFromImmutable($from), 'end' => DateTime::createFromImmutable($to)],
			]],
			'prop-filters' => [],
			'is-not-defined' => false,
			'time-range' => null,
		];
		[$id, $type] = self::target($calendarId);
		return array_values(array_map('strval', $this->backend()->calendarQuery($id, $filters, $type)));
	}

	/**
	 * Assumes `public function getMultipleCalendarObjects($calendarId, array $uris, $calendarType = self::CALENDAR_TYPE_CALENDAR):array`
	 * (line 1451), which already skips trashed objects.
	 *
	 * @param int $calendarId backend calendar id
	 * @param list<string> $uris object URIs
	 * @return list<array{id:int, uri:string, etag:string, data:string, deleted:bool}> the rows of those URIs that still exist
	 */
	public function objects(int $calendarId, array $uris): array {
		if ($uris === []) {
			return [];
		}
		[$id, $type] = self::target($calendarId);
		return array_values(array_map([$this, 'objectRow'], $this->backend()->getMultipleCalendarObjects($id, $uris, $type)));
	}

	/**
	 * Reads the row straight from `calendarobjects`, trashed ones included. `CalDavBackend::getCalendarObject()`
	 * (line 1398) memoizes rows per backend instance and the write goes through another instance (the DAV
	 * server), so after a write it would hand back the row as it was before: the read-back that proves a write
	 * must not use that cache.
	 *
	 * @param int $calendarId backend calendar id
	 * @param string $uri object URI
	 * @return array{id:int, uri:string, etag:string, data:string, deleted:bool}|null the row, or null when no live object has that URI
	 * @throws \Psr\Container\ContainerExceptionInterface when the database cannot be resolved
	 */
	public function object(int $calendarId, string $uri): ?array {
		return $this->freshRow($calendarId, 'uri', $uri, false, null);
	}

	/**
	 * Looks the live object up by its UID inside one calendar, straight from `calendarobjects`
	 * (`CalDavBackend::findCalendarObjectByUid()` is missing in 33.0.2, and `getCalendarObject()` is cached).
	 *
	 * @param int $calendarId backend calendar id
	 * @param string $uid iCalendar UID
	 * @param string $component VEVENT or VTODO, matched against `calendarobjects.componenttype`
	 * @return array{id:int, uri:string, etag:string, data:string, deleted:bool}|null the row of that UID, or null when the calendar has none
	 * @throws \Psr\Container\ContainerExceptionInterface when the DAV app or the database cannot be resolved
	 */
	public function objectByUid(int $calendarId, string $uid, string $component): ?array {
		return $this->freshRow($calendarId, 'uid', $uid, true, $component);
	}

	/**
	 * @param int $calendarId backend calendar id
	 * @param string $column "uri" or "uid"
	 * @param string $value value the column must equal
	 * @param bool $liveOnly whether trashed rows are excluded
	 * @param string|null $component component type the row must have; null for any
	 * @return array{id:int, uri:string, etag:string, data:string, deleted:bool}|null the row read again from the backend, or null when it is gone
	 * @throws \Psr\Container\ContainerExceptionInterface when the database cannot be resolved
	 */
	private function freshRow(int $calendarId, string $column, string $value, bool $liveOnly, ?string $component): ?array {
		[$id, $type] = self::target($calendarId);
		$qb = $this->container->get(IDBConnection::class)->getQueryBuilder();
		$qb->select(['id', 'uri', 'etag', 'calendardata', 'deleted_at'])
			->from('calendarobjects')
			->where($qb->expr()->eq('calendarid', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq($column, $qb->createNamedParameter($value)))
			->andWhere($qb->expr()->eq('calendartype', $qb->createNamedParameter($type, IQueryBuilder::PARAM_INT)));
		if ($liveOnly) {
			$qb->andWhere($qb->expr()->isNull('deleted_at'));
		}
		if ($component !== null) {
			$qb->andWhere($qb->expr()->eq('componenttype', $qb->createNamedParameter($component)));
		}
		$result = $qb->setMaxResults(1)->executeQuery();
		// fetch() (OCP since 21): fetchAssociative() exists only from Nextcloud 33, and 32 is supported.
		$row = $result->fetch();
		$result->closeCursor();
		if ($row === false || $row === null) {
			return null;
		}
		$data = $row['calendardata'];
		return [
			'id' => (int)$row['id'],
			'uri' => (string)$row['uri'],
			'etag' => '"' . $row['etag'] . '"',
			'data' => is_resource($data) ? (string)stream_get_contents($data) : (string)$data,
			'deleted' => $row['deleted_at'] !== null,
		];
	}

	/**
	 * Assumes `public function getShares(int $resourceId): array`, whose rows carry `href`
	 * ("principal:principals/users/<uid>" or ".../groups/<gid>") and `readOnly`.
	 *
	 * @param int $calendarId backend calendar id
	 * @return list<array{principal:string, readOnly:bool}> the sharees of the calendar, with their access
	 */
	public function sharesOf(int $calendarId): array {
		$out = [];
		foreach ($this->backend()->getShares($calendarId) as $row) {
			$href = (string)($row['href'] ?? '');
			$out[] = [
				'principal' => str_starts_with($href, 'principal:') ? substr($href, strlen('principal:')) : $href,
				'readOnly' => (bool)($row['readOnly'] ?? false),
			];
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $row backend calendar object row
	 * @return array{id:int, uri:string, etag:string, data:string, deleted:bool} the row in the shape the store answers with
	 */
	private function objectRow(array $row): array {
		return [
			'id' => (int)$row['id'],
			'uri' => (string)$row['uri'],
			'etag' => (string)$row['etag'],
			'data' => (string)$row['calendardata'],
			'deleted' => ($row[self::DELETED_AT] ?? null) !== null,
		];
	}
}
