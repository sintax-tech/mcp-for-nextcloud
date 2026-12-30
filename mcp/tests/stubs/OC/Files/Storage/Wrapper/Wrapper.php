<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OC\Files\Storage\Wrapper;

use OCP\Files\Storage\IStorage;

/** The part of the native storage wrapper MCP overrides, with the bodies of Nextcloud 34.0.4 and 35.0.1. */
class Wrapper {
	/** @var IStorage|null wrapped storage */
	protected ?IStorage $storage;

	/** @param array{storage: IStorage} $parameters wrapped storage */
	public function __construct(array $parameters) {
		$this->storage = $parameters['storage'];
	}

	/** @return IStorage wrapped storage */
	public function getWrapperStorage(): IStorage {
		return $this->storage;
	}

	/** @param string $source internal path @param string $target internal path @return bool native outcome */
	public function rename(string $source, string $target): bool {
		return $this->getWrapperStorage()->rename($source, $target);
	}

	/** @param IStorage $sourceStorage storage the item leaves @param string $sourceInternalPath internal path @param string $targetInternalPath internal path @return bool native outcome */
	public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		return $this->getWrapperStorage()->moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
	}
}
