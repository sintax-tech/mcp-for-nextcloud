<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Groups;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies;
use OCA\Mcp\Db\IdentityKey;
use OCA\Mcp\Platform\Numbers\DecimalCounter;

/** One group's restriction of a family; absence is represented by null, never an empty item set. */
final readonly class GroupScope {
	/** Most distinct resources one group may select for one family. */
	public const MAX_ITEMS = 200;

	/**
	 * @param string $groupId Exact native GID, independent of every UID and grant lifecycle.
	 * @param string $module A registered scope family.
	 * @param string $policyRev Canonical revision of the policy commit saving this set.
	 * @param list<string> $items Canonical, unique resource identities in family order; empty denies all.
	 * @throws InvalidArgumentException When any field is invalid or the item set is not canonical.
	 */
	public function __construct(public string $groupId, public string $module, public string $policyRev, public array $items) {
		IdentityKey::group($groupId);
		DecimalCounter::validate($policyRev, DecimalCounter::MAX);
		if (self::normalize($module, $items) !== $items) {
			throw new InvalidArgumentException('Group scope items are not canonical');
		}
	}

	/**
	 * @param string $module A registered scope family.
	 * @param array<mixed> $items Submitted resource identities.
	 * @return list<string> Unique canonical identities, sorted by their family.
	 * @throws InvalidArgumentException For an invalid identity, non-list or oversized distinct set.
	 */
	public static function normalize(string $module, array $items): array {
		$identity = ScopeFamilies::for($module);
		if (!array_is_list($items)) {
			throw new InvalidArgumentException('Invalid group scope items');
		}
		$unique = [];
		foreach ($items as $id) {
			if (!is_string($id) || !$identity->accepts($id)) {
				throw new InvalidArgumentException('Invalid group scope identity');
			}
			$unique[IdentityKey::resource($module, $id)] = $id;
			if (count($unique) > self::MAX_ITEMS) {
				throw new InvalidArgumentException('Too many group scope items');
			}
		}
		$result = array_values($unique);
		usort($result, $identity->compare(...));
		return $result;
	}
}
