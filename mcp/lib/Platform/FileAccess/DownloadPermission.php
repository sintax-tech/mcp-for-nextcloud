<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\Files\Node;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;
use OCP\Share\IShare;

/** Enforces the native download attribute separately from the read ACL and MCP visibility. */
final class DownloadPermission {
	/**
	 * @param Node $node The node as resolved in the actor's mount, after the visibility and read checks.
	 * @return void
	 * @throws ToolFailure When the share disallows downloads or its policy cannot be determined.
	 */
	public static function assertAllowed(Node $node): void {
		if (!self::allows($node)) {
			throw new ToolFailure(Translator::t('Downloading the contents of this file is not allowed.'));
		}
	}

	/**
	 * @param Node $node The node as resolved in the actor's mount.
	 * @return bool Whether the node passes the download attribute check.
	 */
	public static function allows(Node $node): bool {
		try {
			$storage = $node->getStorage();
			if (!$storage instanceof IStorage) {
				return false;
			}
			if (!$storage->instanceOfStorage(ISharedStorage::class)) {
				return true;
			}
			// Nextcloud storage wrappers forward getShare() without implementing ISharedStorage.
			/** @var ISharedStorage $storage */
			$share = $storage->getShare();
			return $share instanceof IShare && $share->getAttributes()?->getAttribute('permissions', 'download') !== false;
		} catch (\Throwable) {
			return false;
		}
	}
}
