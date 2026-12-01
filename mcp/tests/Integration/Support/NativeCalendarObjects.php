<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Support;

use OCA\DAV\CalDAV\CalDavBackend;
use OCP\Server;

/** Native DAV snapshots after HTTP mutations, without getCalendarObject's request-local cache on NC34/35. */
final class NativeCalendarObjects {
	/** Static native observer only. */
	private function __construct() {
	}

	/**
	 * getMultipleCalendarObjects reads storage afresh on both pins; no cache reset, retry or product store is used.
	 * @param int $id Calendar created by the calling test's fixture ledger.
	 * @return array<string,array<string,mixed>> Live native objects and bytes/ETags keyed by URI.
	 */
	public static function read(int $id): array {
		$backend = Server::get(CalDavBackend::class);
		$uris = array_column($backend->getCalendarObjects($id), 'uri');
		$rows = array_column($backend->getMultipleCalendarObjects($id, $uris), null, 'uri');
		ksort($rows);
		return $rows;
	}

	/**
	 * This native UID lookup is also uncached and can observe the retained trash row independently of a MCP receipt.
	 * @param int $id Fixture calendar.
	 * @param string $uid UID read from the stored iCalendar object.
	 * @param bool $deleted Whether to select only the native trash.
	 * @return array<string,mixed>|null Exact native object, or absence.
	 */
	public static function byUid(int $id, string $uid, bool $deleted = false): ?array {
		return Server::get(CalDavBackend::class)->findCalendarObjectByUid($id, $uid, CalDavBackend::CALENDAR_TYPE_CALENDAR, $deleted);
	}
}
