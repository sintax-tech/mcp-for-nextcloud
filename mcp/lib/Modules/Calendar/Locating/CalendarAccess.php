<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use OCA\Mcp\Platform\Dav\Calendar;

use OCA\Mcp\Modules\Calendar\Failures\CalendarException;

/**
 * Resolves the calendars a user may see and write, re-reading the backend on every call.
 */
class CalendarAccess {
	/** Principal prefix of Nextcloud users. */
	private const PRINCIPAL_PREFIX = 'principals/users/';
	/** Base of the DAV path the tools expose. */
	private const PATH_PREFIX = '/remote.php/dav/calendars/';
	/** URI of the system-generated, read-only birthday calendar. */
	private const BIRTHDAY_URI = 'contact_birthdays';

	/**
	 * @param CalendarStore $store calendar storage port
	 */
	public function __construct(private CalendarStore $store) {}

	/**
	 * Lists the user's visible event calendars: owned or shared, not trashed, supporting VEVENT; and, for events, the
	 * user's subscriptions, read-only, under a negative id (see CalendarStore). A subscription whose URI a calendar
	 * already takes is left out, so that a path always names one calendar.
	 *
	 * @param string $userId authenticated UID
	 * @param string $component VEVENT for event calendars, VTODO for task lists
	 * @return list<Calendar> the calendars the user may see, re-read from the backend
	 */
	public function visible(string $userId, string $component = 'VEVENT'): array {
		$out = [];
		foreach ($this->store->calendarsForPrincipal(self::PRINCIPAL_PREFIX . $userId) as $row) {
			if ($row['deleted'] || ($row['components'] !== [] && !in_array($component, $row['components'], true))) {
				continue;
			}
			$owner = $row['ownerPrincipal'];
			$ownerId = str_starts_with($owner, self::PRINCIPAL_PREFIX) ? substr($owner, strlen(self::PRINCIPAL_PREFIX)) : $owner;
			$birthday = $row['uri'] === self::BIRTHDAY_URI || str_starts_with($row['uri'], self::BIRTHDAY_URI . '_shared_by_');
			$out[] = new Calendar(
				$row['id'],
				$row['uri'],
				$row['displayName'],
				$ownerId,
				$owner,
				!$row['readOnly'] && !$birthday,
				self::PATH_PREFIX . rawurlencode($userId) . '/' . rawurlencode($row['uri']) . '/',
			);
		}
		if ($component === 'VEVENT') {
			$taken = array_map(static fn (Calendar $calendar): string => $calendar->uri, $out);
			foreach ($this->store->subscriptionsForPrincipal(self::PRINCIPAL_PREFIX . $userId) as $row) {
				if ($row['id'] <= 0 || in_array($row['uri'], $taken, true)) {
					continue;
				}
				$out[] = new Calendar(
					-$row['id'],
					$row['uri'],
					$row['displayName'],
					$userId,
					self::PRINCIPAL_PREFIX . $userId,
					false,
					self::PATH_PREFIX . rawurlencode($userId) . '/' . rawurlencode($row['uri']) . '/',
				);
			}
		}
		return $out;
	}

	/**
	 * Resolves a tool path to one of the user's visible calendars.
	 *
	 * @param string $userId authenticated UID
	 * @param string $path "/remote.php/dav/calendars/<uid>/<uri>/", trailing slash optional
	 * @param string $component VEVENT for event calendars, VTODO for task lists
	 * @return Calendar the visible calendar at that path
	 * @throws CalendarException when the path is foreign, malformed or not visible
	 */
	public function resolve(string $userId, string $path, string $component = 'VEVENT'): Calendar {
		$uri = $this->uriFromPath($userId, $path);
		foreach ($this->visible($userId, $component) as $calendar) {
			if ($calendar->uri === $uri) {
				return $calendar;
			}
		}
		throw CalendarException::notFound();
	}

	/**
	 * Resolves a calendar and requires write access to it.
	 *
	 * @param string $userId authenticated UID
	 * @param string $path calendar path
	 * @param string $component VEVENT for event calendars, VTODO for task lists
	 * @return Calendar the visible calendar at that path, which the user may write
	 * @throws CalendarException when not visible or not writable
	 */
	public function resolveWritable(string $userId, string $path, string $component = 'VEVENT'): Calendar {
		$calendar = $this->resolve($userId, $path, $component);
		if (!$calendar->writable) {
			throw CalendarException::forbidden();
		}
		return $calendar;
	}

	/**
	 * @param string $userId authenticated UID
	 * @param string $path calendar path
	 * @return string decoded calendar URI
	 * @throws CalendarException when the path does not point into the user's own calendar home
	 */
	private function uriFromPath(string $userId, string $path): string {
		if (!str_starts_with($path, self::PATH_PREFIX)) {
			throw CalendarException::notFound();
		}
		$segments = explode('/', rtrim(substr($path, strlen(self::PATH_PREFIX)), '/'));
		if (count($segments) !== 2 || rawurldecode($segments[0]) !== $userId) {
			throw CalendarException::notFound();
		}
		$uri = rawurldecode($segments[1]);
		if ($uri === '' || str_contains($uri, '/') || str_contains($uri, "\0") || $uri === '.' || $uri === '..') {
			throw CalendarException::notFound();
		}
		return $uri;
	}
}
