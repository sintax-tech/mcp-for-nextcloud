<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\MyDay;

use DateTimeZone;

/** Read-only cache-only port for unread mail summary in routines_my_day. */
interface MyDayMailRead {
	/**
	 * Cached unread count and latest unread messages without contacting IMAP, or null when Mail is unavailable.
	 *
	 * @param string $userId authenticated actor
	 * @param DateTimeZone $timeZone actor's display timezone
	 * @param int $limit maximum unread messages returned
	 * @return array{unreadCount:int|null, countExact:bool, messagesPartial:bool, messages:list<array<string, mixed>>, truncated:bool}|null
	 */
	public function unread(string $userId, DateTimeZone $timeZone, int $limit): ?array;
}
