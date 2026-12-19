<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

/** Enumerates only subscriptions belonging to the requested native principal. */
interface SubscriptionStore extends \OCA\Mcp\Platform\Dav\CalDavObjects {
	/**
	 * @param string $principalUri authenticated user's principal
	 * @return list<array{id:int, uri:string, displayName:string, sourceHost:?string, lastUpdated:?int, color?:?string}> native feed metadata; sourceHost is only the scheme and host of the feed, never its URL
	 */
	public function subscriptionsForPrincipal(string $principalUri): array;
	/**
	 * @param int $calendarId native subscription id
	 * @param \DateTimeImmutable $from inclusive start
	 * @param \DateTimeImmutable $to exclusive end
	 * @return list<string> cached event URIs in the window
	 */
	public function eventUrisInRange(int $calendarId, \DateTimeImmutable $from, \DateTimeImmutable $to): array;

	/**
	 * @param int $calendarId native subscription id
	 * @param list<string> $uris cached event URIs
	 * @return list<array{id:int, uri:string, etag:string, data:string, deleted:bool}> cached objects
	 */
	public function objects(int $calendarId, array $uris): array;
}

