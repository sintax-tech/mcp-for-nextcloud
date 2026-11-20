<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\CrossStorageMessages;
use OCP\Files\IHomeStorage;
use OCP\Files\Node;
use OCP\Files\Storage\ISharedStorage;

/** Limits new cross-storage admission to the actor's home and native Team folder mounts. */
final class CrossStorageBoundary {
	/** @param Node $source admitted source @param Node $destination admitted receiving folder @param string $actor authenticated actor @return void @throws ToolFailure for every unsupported mount */
	public static function assertSupported(Node $source, Node $destination, string $actor): void {
		if (!self::supported($source, $actor) || !self::supported($destination, $actor)) {
			throw new ToolFailure(CrossStorageMessages::unsupported());
		}
	}

	/** @param Node $node one end of the move @param string $actor authenticated actor @return bool true only for a known home or native group mount, never received/federated/external mounts */
	private static function supported(Node $node, string $actor): bool {
		try {
			$storage = $node->getStorage();
			$type = $node->getMountPoint()?->getMountType() ?? '';
			if ($storage->instanceOfStorage(ISharedStorage::class) || in_array($type, ['shared', 'external'], true)) {
				return false;
			}
			// GroupMountPoint publishes the native 'group' mount type, including older Team folders.
			if ($type === 'group') {
				return true;
			}
			return in_array($type, ['', 'home'], true) && $storage->instanceOfStorage(IHomeStorage::class)
				&& $node->getOwner()?->getUID() === $actor;
		} catch (\Throwable) {
			return false;
		}
	}
}
