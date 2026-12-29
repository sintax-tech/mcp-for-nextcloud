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
	 * @return bool Whether board, ACLs, labels, lists, and copied cards match the plan. */
	public function matches(string $actor, int $id, array $state): bool {
		$actual = $this->boards->read($actor, $id);
		if ($actual['owner'] !== $actor || $actual['title'] !== $state['identity']['title']
			|| $this->native->identity($actor, $id)['color'] !== $state['identity']['color']
			|| $this->rows($actual['members'], 'acl_id') !== $this->rows($state['board']['members'], 'acl_id')) {
			return false;
		}
		$contents = $this->contents->read($actor, $id, array_fill_keys(array_keys($state['options']), true), null);
		return $this->projection($contents) === $this->projection($state['contents']);
	}

	/** @param array<string,mixed> $contents Source or copy content. @return array<string,mixed> Content without new native identities. */
	private function projection(array $contents): array {
		$lists = [];
		foreach ($contents['lists'] as $list) {
			$lists[] = ['title' => $list['title'], 'order' => $list['order'] ?? 999,
				'cards' => $this->rows($contents['cards'][$list['id']] ?? [], 'id')];
		}
		return ['lists' => $lists, 'labels' => $this->rows($contents['labels'], 'id')];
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
