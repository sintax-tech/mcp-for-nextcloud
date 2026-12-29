<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Cloning;

use OCA\Mcp\Modules\Deck\Integration\{BoardCloneContents, DeckBoardClone, DeckMemberBoard};

/** Verifies native clone content with independent reads of the returned board. */
final class BoardCloneReceipt {
	/** @param DeckMemberBoard $boards Authorized board and actual ACLs.
	 * @param DeckBoardClone $native Native identity check.
	 * @param BoardCloneContents $contents Read-back of all copied fields. */
	public function __construct(private DeckMemberBoard $boards, private DeckBoardClone $native, private BoardCloneContents $contents) {}

	/** @param string $actor Expected new owner. @param int $id Exact ID returned by Deck.
	 * @param array<string,mixed> $state Approved source.
	 * @return array{board:bool,access:bool,labels:bool,lists:bool,cards:bool} What matches the approved clone. */
	public function checks(string $actor, int $id, array $state): array {
		$actual = $this->boards->read($actor, $id);
		$contents = $this->contents->read($actor, $id, array_fill_keys(array_keys($state['options']), true), null);
		[$expectedLists, $expectedCards] = $this->ordered($state['contents']);
		[$actualLists, $actualCards] = $this->ordered($contents);
		return [
			'board' => $actual['owner'] === $actor && $actual['title'] === $state['identity']['title']
				&& $this->native->identity($actor, $id)['color'] === $state['identity']['color'],
			'access' => $this->rows($actual['members'], 'acl_id') === $this->rows($state['board']['members'], 'acl_id'),
			'labels' => $this->rows($contents['labels'], 'id') === $this->rows($state['contents']['labels'], 'id'),
			'lists' => $actualLists === $expectedLists,
			'cards' => $actualCards === $expectedCards,
		];
	}

	/** @param array<string,mixed> $contents Source or copy content. @return array{array,array} Lists and grouped cards without new identities. */
	private function ordered(array $contents): array {
		$rows = $contents['lists'];
		usort($rows, static fn (array $a, array $b): int =>
			[$a['order'] ?? 999, $a['id']] <=> [$b['order'] ?? 999, $b['id']]);
		$lists = $cards = [];
		foreach ($rows as $list) {
			$lists[] = ['title' => $list['title'], 'order' => $list['order'] ?? 999];
			$members = $this->rows($contents['cards'][$list['id']] ?? [], 'id');
			if ($members !== []) {
				$cards[] = [$lists[array_key_last($lists)], $members];
			}
		}
		return [$lists, $cards];
	}

	/** @param list<array<string,mixed>> $rows Native rows. @param string $id Replaced identity field.
	 * @return list<array<string,mixed>> Order-independent values for content comparison. */
	private function rows(array $rows, string $id): array {
		$values = array_map(static function (array $row) use ($id): array {
			unset($row[$id]);
			return $row;
		}, $rows);
		sort($values);
		return $values;
	}
}
