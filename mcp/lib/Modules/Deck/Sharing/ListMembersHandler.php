<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Sharing;

use OCA\Mcp\Modules\Deck\Integration\DeckMemberBoard;
use OCA\Mcp\Modules\Deck\Presentation\DeckMemberText;

/** Lists exact ACL entries separately from people that Deck allows as assignees. */
final class ListMembersHandler {
	/** @param DeckMemberBoard $boards Native scoped board and assignee reader. */
	public function __construct(private DeckMemberBoard $boards) {}

	/** @param int $id Board ID.
	 * @param string $actor Caller UID.
	 * @return array<string,mixed> Visible owner, ACLs and assignment candidates. */
	public function handle(int $id, string $actor): array {
		$board = $this->boards->read($actor, $id);
		unset($board['delegation']);
		$direct = [];
		foreach ($board['members'] as $member) {
			if (in_array($member['type'], ['user', 'federated_user'], true)) {
				$direct[$member['participant_id']] = true;
			}
		}
		foreach ($this->boards->assignees($actor, $id) as $candidate) {
			$board['eligible_assignees'][] = $candidate + ['access' => match (true) {
				$candidate['id'] === $board['owner'] => 'owner',
				isset($direct[$candidate['id']]) => 'direct',
				default => 'group_or_team',
			}];
		}
		return DeckMemberText::result(DeckMemberText::listing($board));
	}
}
