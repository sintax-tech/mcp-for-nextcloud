<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Trash;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\{ToolResult, ToolFailure};
use OCA\Mcp\Modules\Deck\Integration\{DeckErrors, DeckTrash, TrashRetention, TrashTarget};
use OCA\Mcp\Modules\Deck\Presentation\DeckTrashText;
use OCA\Mcp\Platform\Time\UserTimezone;

/** Pages authorized native archive and trash results after applying protections. */
final class ListTrashHandler {
	public const DEFAULT_LIMIT = 25;
	public const MAX_LIMIT = 100;
	public const MAX_OFFSET = 10000;

	/**
	 * @param DeckTrash $trash Scoped native archive and trash reader.
	 * @param TrashRetention $retention Server retention configuration and clock.
	 * @param UserTimezone $timezones Display timezone for the authenticated account.
	 */
	public function __construct(private DeckTrash $trash, private TrashRetention $retention, private UserTimezone $timezones) {}

	/** @param array<string,mixed> $arguments Validated board and paging parameters.
	 * @param string $actor Authenticated caller.
	 * @param bool $archived Select the archive instead of the trash.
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
			$zone = $this->timezones->forUser($actor);
			$page = array_map(fn ($item): array => $this->row($item, $seconds, $zone), array_slice($items, $offset, $limit));
		} catch (PolicyUnavailable $error) {
			throw $error;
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

	/** @param array<string,mixed> $row Admitted item.
	 * @param int|null $seconds Retention, or null for archived cards.
	 * @param \DateTimeZone $zone Caller timezone.
	 * @return array<string,mixed> Identity, container ID, and the item's own trash clock when applicable. */
	private function row(array $row, ?int $seconds, \DateTimeZone $zone): array {
		$deletedAt = $row['deletedAt'];
		unset($row['deletedAt']);
		if ($seconds !== null) {
			$row += $this->retention->window($deletedAt, $seconds);
			$row['message'] = DeckTrashText::deadline($row['restore_until'], $zone, $row['expired']);
		}
		return $row;
	}
}
