<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\Files\Folder;
use OCP\Files\Storage\IStorage;

/** Checks the same namespace in the node view, storage and cache while the destination is locked. */
final class DestinationAbsence {
	/** @return string Storage-relative child path for a single validated basename. */
	public static function internal(Folder $parent, string $name): string {
		$base = trim($parent->getInternalPath(), '/');
		return $base === '' ? $name : $base . '/' . $name;
	}

	/**
	 * @param callable(): ToolFailure $occupied Refusal appropriate to the operation.
	 * @throws ToolFailure When the name is taken or an existing node is hidden.
	 */
	public static function check(Folder $parent, IStorage $storage, string $name, ?WriteVisibility $visibility, callable $occupied): void {
		if ($parent->nodeExists($name)) {
			if ($visibility !== null) {
				try {
					$visibility->assertVisible($parent->get($name));
				} catch (\Throwable) {
					throw new ToolFailure(CommonMessages::notFound());
				}
			}
			throw $occupied();
		}
		$path = self::internal($parent, $name);
		if ($storage->file_exists($path) || (int)$storage->getCache($path)->getId($path) > 0) {
			throw $occupied();
		}
	}
}
