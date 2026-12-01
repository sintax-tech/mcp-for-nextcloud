<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use Throwable;

/** Administrative metadata source; excluded resources remain manageable without exposing their content. */
final class NativeCollectionResources implements CollectionResources {
	/** @param CalendarCollections $calendars Calendar module metadata, independent of MCP policy.
	 * @param DeckCollections $boards Deck module metadata, independent of MCP policy.
	 */
	public function __construct(private CalendarCollections $calendars, private DeckCollections $boards) {}

	/** {@inheritDoc} */
	public function assertSelectable(string $actor, CollectionIdentity $identity): void {
		foreach ($this->candidates($actor, $identity->kind) as $candidate) {
			if ($candidate['resourceId'] === $identity->resourceId) { return; }
		}
		throw new InvalidArgumentException('Collection not available');
	}

	/** @param string $actor Administrator UID. @param string $kind Exact requested native collection kind.
	 * @return list<array{kind:string,resourceId:string,name:string}> Metadata only, for subsequent admin paging.
	 * @throws PolicyUnavailable On unavailable or malformed native metadata.
	 * @throws InvalidArgumentException On an unsupported collection kind.
	 */
	public function candidates(string $actor, string $kind): array {
		new CollectionIdentity($kind, '1');
		try {
			$rows = ($kind === 'deck.board' ? $this->boards : $this->calendars)->collections($actor);
			$out = [];
			foreach ($rows as $row) {
				$identity = new CollectionIdentity($row['kind'], $row['resourceId']);
				if (!is_string($row['name'])) { throw new InvalidArgumentException(); }
				if ($identity->kind === $kind) {
					$out[] = ['kind' => $identity->kind, 'resourceId' => $identity->resourceId, 'name' => $row['name']];
				}
			}
			return $out;
		} catch (Throwable) { throw new PolicyUnavailable('Collection metadata unavailable'); }
	}
}
