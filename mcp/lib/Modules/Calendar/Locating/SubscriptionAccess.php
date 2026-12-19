<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\ResourceScope\ScopeReader;
use OCA\Mcp\Platform\Dav\Calendar;

/** Returns read-only external subscriptions allowed by Calendar read and resource scope. */
final class SubscriptionAccess {
	/**
	 * @param SubscriptionStore $store native subscriptions of the authenticated principal
	 * @param GrantPolicy $grants effective administrator grants
	 * @param ScopeReader $scope operation resource restrictions
	 */
	public function __construct(private SubscriptionStore $store, private GrantPolicy $grants, private ScopeReader $scope) {}

	/**
	 * @param string $userId authenticated UID
	 * @return list<Calendar> read-only subscriptions within the independent subscription scope identities
	 */
	public function visible(string $userId): array {
		$this->scope->assertReadable($userId, 'calendar');
		if (!$this->grants->granted($userId, 'calendar', 'read')) {
			return [];
		}
		$out = [];
		foreach ($this->store->subscriptionsForPrincipal('principals/users/' . $userId) as $row) {
			if ($row['id'] <= 0 || !$this->scope->inScope($userId, 'calendar', 'subscription:' . $row['id'])) {
				continue;
			}
			$out[] = new Calendar($row['id'], $row['uri'], $row['displayName'], $userId,
				'principals/users/' . $userId, false,
				'/remote.php/dav/calendars/' . rawurlencode($userId) . '/' . rawurlencode($row['uri']) . '/',
				true, $row['sourceHost'], $row['lastUpdated'], color: $row['color'] ?? null);
		}
		return $out;
	}
}
