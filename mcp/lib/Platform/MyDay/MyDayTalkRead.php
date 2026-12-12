<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\MyDay;

/** Read-only port for unread Talk conversations and bounded mention detection in routines_my_day. */
interface MyDayTalkRead {
	/**
	 * Unread Talk conversations and bounded mention scan without marking anything read, or null when Talk is unavailable.
	 *
	 * @param string $userId authenticated actor
	 * @param int $limit maximum conversation summaries returned
	 * @return array{unreadConversations:int, conversationsExact:bool, mentionCount:int, mentionScanLimited:bool, conversations:list<array<string, mixed>>, truncated:bool}|null
	 */
	public function unread(string $userId, int $limit): ?array;
}
