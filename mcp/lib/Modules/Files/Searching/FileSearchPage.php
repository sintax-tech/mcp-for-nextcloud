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
	 * @param int $inspected visible items this page looked at, returned or outside the requested folder
	 * @param list<int>|null $next where the search goes on, null when no other visible result is left
	 * @param bool $truncated whether the page stopped at its ceiling, before the end
	 */
	public function __construct(
		public readonly array $entries,
		public readonly int $inspected,
		public readonly ?array $next,
		public readonly bool $truncated = false,
	) {
	}
}
