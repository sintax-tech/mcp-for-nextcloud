<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

use OCP\Files\File;
use OCP\Files\Node;
use OCP\Files\Storage\ISharedStorage;
use Throwable;

/** Separates shared-file content writes from the synthetic UPDATE used to move its mount. */
final class SharedFileUpdate {
	/** Static native capability query; no state to construct. */
	private function __construct() {}

	/**
	 * Only a received file mounted at its root needs the storage's content capability. The storage
	 * applies both source restrictions and aggregate share permissions, including through wrappers.
	 * Native failures never turn an unverified shared-file capability into an allowed update.
	 *
	 * @param Node $node Native node whose listing may contain synthetic mount permissions.
	 * @param string $scope Resolved ownership scope; other mount scopes retain their existing meaning.
	 * @return bool Whether an existing node UPDATE bit can represent content writes.
	 */
	public static function allows(Node $node, string $scope): bool {
		if (!$node instanceof File || $scope !== NodeAccessInfo::SHARED) {
			return true;
		}
		try {
			$storage = $node->getStorage();
			if (!$storage->instanceOfStorage(ISharedStorage::class) || $node->getInternalPath() !== '') {
				return true;
			}
			return $storage->isUpdatable('');
		} catch (Throwable) {
			return false;
		}
	}
}
