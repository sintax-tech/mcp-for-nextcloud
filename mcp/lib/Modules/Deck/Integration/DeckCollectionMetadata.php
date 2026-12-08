<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Mcp\Access\Excluding\{DeckCollections, CollectionIdentity};
use OCA\Mcp\Access\ResourceScope\DeckScopeResources;

/** Reuses SC-DK native board metadata and READ checks, without reading cards or applying MCP policy. */
final class DeckCollectionMetadata implements DeckCollections {
	/** @param DeckScopeResources $native Existing native collection source of the Deck module. */
	public function __construct(private DeckScopeResources $native) {}

	/** {@inheritDoc} */
	public function collections(string $actor): array {
		$rows = $this->native->candidates($actor, 'deck', null)['items'];
		$missing = $this->native->inaccessible($actor, 'deck', array_column($rows, 'id'));
		$out = [];
		foreach ($rows as $row) {
			if (in_array($row['id'], $missing, true)) { continue; }
			$id = new CollectionIdentity('deck.board', $row['id']);
			$out[] = ['kind' => $id->kind, 'resourceId' => $id->resourceId, 'name' => $row['name']];
		}
		return $out;
	}
}
