<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Sharing;

use OCA\Mcp\Modules\Deck\Integration\{DeckMemberBoard, DeckMemberEffects};
use OCA\Mcp\Modules\Deck\Presentation\DeckMemberText;

/** Lists exact ACL entries separately from people that Deck allows as assignees. */
final class ListMembersHandler {
	public const DEFAULT_LIMIT = 20;
	public const MAX_LIMIT = 100;
	public const MAX_OFFSET = 10_000;

	/** @param DeckMemberBoard $boards Native scoped board and assignee reader.
	 * @param DeckMemberEffects $effects Native recipient display names. */
	public function __construct(private DeckMemberBoard $boards, private DeckMemberEffects $effects) {}

	/** @param array<string,mixed> $arguments Board ID and optional pagination.
	 * @param string $actor Caller UID.
	 * @return array<string,mixed> Visible owner, ACLs and assignment candidates. */
	public function handle(array $arguments, string $actor): array {
		$id = $arguments['board_id'];
		$limit = $arguments['limit'] ?? self::DEFAULT_LIMIT;
		$offset = $arguments['offset'] ?? 0;
		$board = $this->boards->read($actor, $id);
		unset($board['delegation']);
		$direct = [];
		foreach ($board['members'] as $member) {
			if (in_array($member['type'], ['user', 'federated_user'], true)) {
				$direct[$member['participant_id']] = true;
			}
		}
		$page = $this->boards->assignees($actor, $id, $limit, $offset);
		$total = max(count($board['members']), $page['total']);
		$board['members'] = array_map(fn (array $entry): array => DeckMemberText::member(
			$entry + ['display_name' => $this->effects->displayName($entry)]),
			array_slice($board['members'], $offset, $limit));
		$next = $offset + $limit;
		$board['next_offset'] = $next < $total && $next <= self::MAX_OFFSET ? $next : null;
		$board['offset_limit_reached'] = $next < $total && $next > self::MAX_OFFSET;
		foreach ($page['items'] as $candidate) {
			$board['eligible_assignees'][] = $candidate + ['access' => match (true) {
				$candidate['id'] === $board['owner'] => 'owner',
				isset($direct[$candidate['id']]) => 'direct',
				default => 'group_or_team',
			}];
		}
		return DeckMemberText::result(DeckMemberText::listing($board));
	}
}
