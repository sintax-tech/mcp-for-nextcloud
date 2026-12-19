<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\Dav;

use OCA\Mcp\Platform\Text\VisibleText;
use DateTimeZone;
use Closure;

/**
 * A calendar as seen by one user: backend identity, owner and effective write access.
 */
final class Calendar {
	/**
	 * @param int $id backend id, interpreted together with the subscription flag
	 * @param string $uri URI in the user's calendar home (shared ones end in "_shared_by_<owner>")
	 * @param string $name display name
	 * @param string $ownerId UID of the owner
	 * @param string $ownerPrincipal owner principal, e.g. "principals/users/bob"
	 * @param bool $writable whether the viewing user may change its events
	 * @param string $path DAV path used by the tools, "/remote.php/dav/calendars/<uid>/<uri>/"
	 * @param bool $subscription whether this is untrusted third-party cached content
	 * @param string|null $sourceHost scheme and host of the subscription feed, never its full URL (#93)
	 * @param int|null $lastUpdated last known successful feed refresh, null when unavailable
	 * @param Closure(bool):DateTimeZone|null $timezoneResolver Deferred native metadata, invoked only for floating event operations.
	 * @param DateTimeZone $timezone Native floating timezone; internal metadata omitted from the published toArray shape.
	 * @param string|null $color Native calendar color for display.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $uri,
		public readonly string $name,
		public readonly string $ownerId,
		public readonly string $ownerPrincipal,
		public readonly bool $writable,
		public readonly string $path,
		public readonly bool $subscription = false,
		public readonly ?string $sourceHost = null,
		public readonly ?int $lastUpdated = null,
		public readonly DateTimeZone $timezone = new DateTimeZone('UTC'),
		public readonly ?Closure $timezoneResolver = null,
		public readonly ?string $color = null,
	) {}

	/** @param bool $required Whether an applicable occurrence rule requires an exact native zone.
	 * @return DateTimeZone Deferred native result; plain fixture calendars retain their explicit internal zone.
	 */
	public function resolveTimezone(bool $required): DateTimeZone {
		return $this->timezoneResolver === null ? $this->timezone : ($this->timezoneResolver)($required);
	}

	/**
	 * Keeps the published calendar representation independent of internal subscription metadata.
	 *
	 * @return array{id:int, uri:string, name:string, ownerId:string, ownerPrincipal:string, writable:bool, path:string} original fields in their published order
	 */
	public function toArray(): array {
		return ['id' => $this->id, 'uri' => $this->uri, 'name' => VisibleText::markControls($this->name), 'ownerId' => $this->ownerId,
			'ownerPrincipal' => $this->ownerPrincipal, 'writable' => $this->writable, 'path' => $this->path] + VisibleText::displayPath($this->path);
	}

	/**
	 * @param string $userId viewing user
	 * @return bool whether the calendar belongs to someone else
	 */
	public function ownedByOther(string $userId): bool {
		return $this->ownerId !== $userId;
	}
}
