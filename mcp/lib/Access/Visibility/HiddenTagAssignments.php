<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Visibility;

use OCP\SystemTag\ISystemTagObjectMapper;

/** Asks Nextcloud which recorded files carry an excluded tag, without resolving their nodes. */
final class HiddenTagAssignments {
	/** @param ISystemTagObjectMapper $mapper native tag assignments */
	public function __construct(private ISystemTagObjectMapper $mapper) {
	}

	/**
	 * @param list<int> $ids file ids, read earlier and possibly gone since
	 * @param list<string|int> $hidden excluded tag ids
	 * @return bool whether any of them carries an excluded tag itself
	 */
	public function any(array $ids, array $hidden): bool {
		if ($ids === [] || $hidden === []) {
			return false;
		}
		$hidden = array_map('strval', $hidden);
		foreach ($this->mapper->getTagIdsForObjects(array_map('strval', $ids), 'files') as $tags) {
			if (array_intersect(array_map('strval', $tags), $hidden) !== []) {
				return true;
			}
		}
		return false;
	}
}
