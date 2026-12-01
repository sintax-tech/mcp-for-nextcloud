<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use OCA\Mcp\Access\Excluding\{CalendarCollections, CollectionIdentity};
use OCA\Mcp\Modules\Calendar\Locating\{CalendarAccess, SubscriptionStore};

/** Native collection metadata for administration: no object reads, grants, scopes or feed source URLs. */
final class CalendarCollectionMetadata implements CalendarCollections {
	/** @param CalendarAccess $regular Native regular collection discovery, before MCP filtering.
	 * @param SubscriptionStore $subscriptions Native subscriptions of the same administrator principal.
	 */
	public function __construct(private CalendarAccess $regular, private SubscriptionStore $subscriptions) {}

	/** {@inheritDoc} */
	public function collections(string $actor): array {
		$out = [];
		foreach (['VEVENT', 'VTODO'] as $component) {
			foreach ($this->regular->visible($actor, $component) as $calendar) {
				$identity = new CollectionIdentity('calendar.collection', (string)$calendar->id);
				$out[$identity->key()] = ['kind' => $identity->kind, 'resourceId' => $identity->resourceId, 'name' => $calendar->name];
			}
		}
		foreach ($this->subscriptions->subscriptionsForPrincipal('principals/users/' . $actor) as $row) {
			$identity = new CollectionIdentity('calendar.subscription', (string)$row['id']);
			$out[$identity->key()] = ['kind' => $identity->kind, 'resourceId' => $identity->resourceId, 'name' => $row['displayName']];
		}
		return array_values($out);
	}
}
