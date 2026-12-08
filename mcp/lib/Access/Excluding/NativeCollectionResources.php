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
		throw new CollectionUnavailable('Collection not available');
	}

	/** @param string $actor Administrator UID. @param string $kind Exact requested native collection kind.
	 * @return list<array{kind:string,resourceId:string,name:string}> Metadata only, for subsequent admin paging.
	 * @throws PolicyUnavailable On unavailable or malformed native metadata.
	 * @throws InvalidArgumentException On an unsupported collection kind.
	 */
	public function candidates(string $actor, string $kind): array {
		return $this->candidatesForKinds($actor, [$kind]);
	}

	/** @param string $actor Administrator UID. @param list<string> $kinds Exact requested collection kinds.
	 * @return list<array{kind:string,resourceId:string,name:string}> Each native family enumerated once for this call.
	 * @throws InvalidArgumentException For empty/invalid kinds. @throws PolicyUnavailable On any incomplete native result.
	 */
	public function candidatesForKinds(string $actor, array $kinds): array {
		if (!array_is_list($kinds) || $kinds === [] || count($kinds) > 3) { throw new InvalidArgumentException('Invalid collection kinds'); }
		foreach ($kinds as $kind) {
			if (!is_string($kind)) { throw new InvalidArgumentException('Invalid collection kind'); }
			new CollectionIdentity($kind, '1');
		}
		try {
			$out = [];
			foreach ([[$this->boards, ['deck.board']], [$this->calendars, ['calendar.collection', 'calendar.subscription']]] as [$source, $families]) {
				if (array_intersect($kinds, $families) === []) { continue; }
				$rows = $source->collections($actor);
				if (!array_is_list($rows)) { throw new InvalidArgumentException(); }
				foreach ($rows as $row) {
					if (!is_array($row) || !is_string($row['kind'] ?? null) || !is_string($row['resourceId'] ?? null)
						|| !is_string($row['name'] ?? null) || !in_array($row['kind'], $families, true)) { throw new InvalidArgumentException(); }
					$identity = new CollectionIdentity($row['kind'], $row['resourceId']);
					if (in_array($identity->kind, $kinds, true)) {
						$out[] = ['kind' => $identity->kind, 'resourceId' => $identity->resourceId, 'name' => $row['name']];
					}
				}
			}
			return $out;
		} catch (Throwable) { throw new PolicyUnavailable('Collection metadata unavailable'); }
	}
}
