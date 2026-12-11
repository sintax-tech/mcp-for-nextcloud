<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\Mcp\Apps\{ChatAppResources, ToolUi};
use OCA\Mcp\Modules\Deck\Integration\DeckCommentCounts;

/** Projects the same admitted cards and stacks returned by the Deck read handlers. */
final class DeckView {
	private const KEY = 'deck';
	private const DESCRIPTION_LENGTH = 2000;

	/** @param DeckCommentCounts $comments Optional batched count of readable comments. */
	public function __construct(private DeckCommentCounts $comments) {}

	/** @return ToolUi Shared resource for the board and card. */
	public static function ui(): ToolUi {
		return new ToolUi(ChatAppResources::DECK_URI, ['model', 'app'], resultKey: self::KEY);
	}

	/** @param array<string,mixed> $result Original text result.
	 * @param array{cards:list<array<string,mixed>>,limit:int,offset:int,total:?int} $page Admitted cards and paging.
	 * @param string $actor Authenticated caller.
	 * @param int $boardId Admitted board.
	 * @param int $stackId Admitted stack.
	 * @return array<string,mixed> Text plus the page rendered in the board. */
	public function page(array $result, array $page, string $actor, int $boardId, int $stackId): array {
		$shown = array_slice($page['cards'], 0, DeckCommentCounts::MAX_CARDS);
		$counts = $this->comments->forCards($actor, array_column($shown, 'id'));
		$page['cards'] = array_map(static fn (array $card): array => self::cardRow($card, $counts), $page['cards']);
		return $result + ['structuredContent' => [self::KEY => ['mode' => 'cards', 'boardId' => $boardId, 'stackId' => $stackId] + $page]];
	}

	/** @param array<string,mixed> $result Original text result.
	 * @param array<string,mixed> $data Admitted stacks and truncation.
	 * @param int $boardId Admitted board even when it has no stacks.
	 * @return array<string,mixed> Text plus the columns rendered in the board. */
	public function stacks(array $result, array $data, int $boardId): array {
		return $result + ['structuredContent' => [self::KEY => ['mode' => 'stacks', 'boardId' => $boardId] + $data]];
	}

	/** @param array<string,mixed> $result Original text result.
	 * @param array<string,mixed> $card Admitted card with its description.
	 * @param string $actor Authenticated caller.
	 * @return array<string,mixed> Text plus the card and its plain-text preview. */
	public function detail(array $result, array $card, string $actor): array {
		$row = self::cardRow($card, $this->comments->forCards($actor, [$card['id']]));
		$row['description'] = mb_substr($card['description'], 0, self::DESCRIPTION_LENGTH);
		return $result + ['structuredContent' => [self::KEY => ['mode' => 'detail', 'card' => $row]]];
	}

	/** @param array<string,mixed> $card Admitted Deck fields.
	 * @param array<int,int> $counts Authorized counts.
	 * @return array<string,mixed> Fields rendered in the board or detail. */
	private static function cardRow(array $card, array $counts): array {
		$row = array_intersect_key($card, array_fill_keys([
			'id', 'boardId', 'stackId', 'title', 'assignedUsers', 'labels', 'duedate', 'overdue', 'done',
		], true));
		return isset($counts[$card['id']]) ? $row + ['commentsCount' => $counts[$card['id']]] : $row;
	}
}
