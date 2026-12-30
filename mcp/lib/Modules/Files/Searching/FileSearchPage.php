<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Searching;

/**
 * One page of files_search. Nothing in it tells of an item the actor may not see through MCP: neither the counts nor the
 * position, which only leaves the server sealed ({@see FileSearchCursor}).
 */
final class FileSearchPage {
	/**
	 * @param list<array<string, mixed>> $entries admitted entries with their native IDs
	 * @param int $inspected visible items of the searched folder this page examined: the returned ones and, when another page follows, the one that proves it
	 * @param list<int>|null $next where the search goes on, null when there is no page to ask for
	 * @param bool $more whether another visible result was met; a page to ask for after a failure does not prove one
	 * @param bool $truncated whether the search stopped, at a failure or at its ceiling, before it looked at everything; only items listed or met in the searched folder decide it
	 * @param bool $title whether a search by content looked in titles
	 * @param bool $content whether a search by content looked in contents
	 */
	public function __construct(
		public readonly array $entries,
		public readonly int $inspected,
		public readonly ?array $next,
		public readonly bool $more = false,
		public readonly bool $truncated = false,
		public readonly bool $title = true,
		public readonly bool $content = true,
	) {
	}
}
