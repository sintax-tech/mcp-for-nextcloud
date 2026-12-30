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
	 * @param list<int>|null $next where the search goes on, null when no other visible result was met
	 * @param bool $truncated whether the page stopped before it was full, with more to search; only visible items decide it
	 * @param bool $title whether titles were searched too, which only a search by content can tell
	 */
	public function __construct(
		public readonly array $entries,
		public readonly int $inspected,
		public readonly ?array $next,
		public readonly bool $truncated = false,
		public readonly bool $title = true,
	) {
	}
}
