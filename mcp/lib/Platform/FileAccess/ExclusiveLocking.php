<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

use OCP\Files\Storage\ILockingStorage;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;

/** Transactional locking must be active and the selected storage must support it when supplied. */
final class ExclusiveLocking {
	/**
	 * @param IConfig $config Nextcloud configuration
	 * @param ILockingProvider $provider active server provider
	 * @param IStorage|null $storage check the storage wrapper as well when the caller relies on it directly
	 * @return bool whether the required locking is available
	 */
	public static function available(IConfig $config, ILockingProvider $provider, ?IStorage $storage = null): bool {
		return $config->getSystemValueBool('filelocking.enabled', true)
			&& !$provider instanceof \OC\Lock\NoopLockingProvider
			&& ($storage === null || ($storage instanceof ILockingStorage && $storage->instanceOfStorage(ILockingStorage::class)));
	}
}
