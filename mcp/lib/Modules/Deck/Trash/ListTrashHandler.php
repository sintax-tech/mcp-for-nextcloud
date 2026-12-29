<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Trash;

use OCA\Mcp\Mcp\Tools\Results\{ToolResult, ToolFailure};
use OCA\Mcp\Modules\Deck\Integration\{DeckErrors, DeckTrash, TrashRetention, TrashTarget};
use OCA\Mcp\Modules\Deck\Presentation\DeckTrashText;

/** Pages authorized native archive and trash results after applying protections. */
final class ListTrashHandler {
	public const DEFAULT_LIMIT = 25;
	public const MAX_LIMIT = 100;
	public const MAX_OFFSET = 10000;

	public function __construct(private DeckTrash $trash, private TrashRetention $retention) {}

	/** @param array<string,mixed> $arguments Validated board and paging parameters.
	 * @return array<string,mixed> Visible result page with reusable IDs. */
	public function list(array $arguments, string $actor, bool $archived): array {
		$boardId = $arguments['board_id'] ?? null;
		$offset = $arguments['offset'] ?? 0;
		$limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
		try {
			$items = $archived ? $this->trash->archived($actor, $boardId) : $this->trash->deleted($actor, $boardId);
			$items = array_map(TrashTarget::listing(...), $items);
			usort($items, static fn ($a, $b): int =>
				[-(int)$a['deletedAt'], $a['type'], (int)$a['id']]
				<=> [-(int)$b['deletedAt'], $b['type'], (int)$b['id']]);
			$seconds = $archived ? null : $this->retention->seconds();
			$page = array_map(fn ($item): array => $this->row($item, $seconds), array_slice($items, $offset, $limit));
		} catch (\Throwable $error) {
			throw new ToolFailure(DeckErrors::messageFor($error));
		}
		$data = [
			'board_id' => $boardId, 'items' => $page, 'offset' => $offset, 'limit' => $limit,
			'next_offset' => $offset + $limit < count($items) && $offset + $limit <= self::MAX_OFFSET ? $offset + $limit : null,
			'untrusted_content' => true,
		];
		return ToolResult::structured(ToolResult::encode($data), $data);
	}

	/** @return array<string,mixed> Identity, container ID, and the item's own trash clock when applicable. */
	private function row(array $row, ?int $seconds): array {
		$deletedAt = $row['deletedAt'];
		unset($row['deletedAt']);
		if ($seconds !== null) {
			$row += $this->retention->window($deletedAt, $seconds);
			$row['message'] = DeckTrashText::deadline($row['restore_until']);
		}
		return $row;
	}
}
