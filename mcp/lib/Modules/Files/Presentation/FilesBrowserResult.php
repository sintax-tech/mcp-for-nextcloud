<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;

/** Builds the browser from the same admitted entries that the Files tools return as text. */
final class FilesBrowserResult {
	/** Screen data filtered by the MCP transport. */
	public const KEY = 'filesBrowser';
	public const MAX_PAGE_SIZE = 50;

	/**
	 * @param array<string|int, mixed> $text data in the tool's original text format
	 * @param list<array<string, mixed>> $entries admitted entries with native IDs
	 * @param array<string, mixed> $view browser mode, location and pagination, when applicable
	 * @return array<string, mixed> standard MCP result with the browser data beside the original text
	 */
	public static function render(array $text, array $entries, array $view): array {
		$rows = array_map(static fn (array $entry): array => [
			'id' => (string)$entry['id'],
			'name' => $entry['name'],
			'path' => '/' . ltrim($entry['path'], '/'),
			'isDir' => $entry['isDir'],
			'size' => $entry['size'],
			'mtime' => $entry['mtime'],
			'mime' => $entry['contentType'] ?? $entry['mime'],
		] + array_intersect_key($entry, ['displayPath' => true]), $entries);
		return ToolResult::json($text) + ['structuredContent' => [self::KEY => $view + ['entries' => $rows]]];
	}

	/**
	 * @param list<array<string, mixed>> $entries admitted entries with native IDs
	 * @return list<array<string, mixed>> entries in the original text shape
	 */
	public static function textEntries(array $entries): array {
		return array_map(static fn (array $entry): array => array_diff_key($entry, ['id' => true]), $entries);
	}
}
