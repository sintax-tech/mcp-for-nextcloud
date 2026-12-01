<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use OCA\Mcp\Access\Excluding\CollectionExclusionSnapshot;
use OCA\Mcp\Access\Excluding\{CalendarObjectScope, CalendarCollections, CollectionExclusions, CollectionExclusionStore, CollectionIdentity};

/** Native reminders use a UID hash with no resolvable collection: fail closed when calendar exclusions exist. */
final class CalendarNotificationCollections implements CalendarObjectScope {
	/** @param CollectionExclusions $exclusions Current global collection policy.
	 * @param CalendarCollections $native Actor-owned native collection metadata, never event contents.
	 */
	public function __construct(private CollectionExclusions $exclusions, private CalendarCollections $native) {}

	/** {@inheritDoc} */
	public function allows(string $actor, string $objectType, string $objectId, ?CollectionExclusionSnapshot $snapshot = null): bool {
		$excluded = $snapshot?->identities() ?? $this->exclusions->snapshot();
		if (!CollectionExclusionStore::hasKind($excluded, 'calendar.collection', 'calendar.subscription')) { return true; }
		$collections = $this->native->collections($actor);
		$applies = false;
		foreach ($collections as $collection) {
			$identity = new CollectionIdentity($collection['kind'], $collection['resourceId']);
			$applies = isset($excluded[$identity->key()]) || $applies;
		}
		if (!$applies) { return true; }

		// NC34/35 PushProvider sets objectType=dav and objectId=sha256(UID); there is no origin collection to recover.
		if ($objectType === 'dav') { return false; }
		// Exact collection identities may be admitted only after fresh native metadata proves the actor reaches them.
		$kind = match ($objectType) { 'calendar' => 'calendar.collection', 'subscription' => 'calendar.subscription', default => null };
		if ($kind === null || preg_match('/^[1-9][0-9]*$/D', $objectId) !== 1 || (string)(int)$objectId !== $objectId) { return false; }
		foreach ($collections as $collection) {
			if ($collection['kind'] === $kind && $collection['resourceId'] === $objectId) {
				return !isset($excluded[(new CollectionIdentity($kind, $objectId))->key()]);
			}
		}
		return false;
	}
}
