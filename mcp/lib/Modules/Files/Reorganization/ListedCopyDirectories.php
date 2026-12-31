<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\DestinationWrite;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\WriteVisibility;
use OCP\Files\Folder;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/** Keeps each listed-copy directory fixed while the View creates descendants under their own destination locks. */
final class ListedCopyDirectories {
	/** @var list<Folder> Created directories with locks held in order of acquisition. */
	private array $held = [];

	/**
	 * @param string $path User-relative destination for the receipt.
	 * @param callable(): void $recheckSource Revalidates the manifest identity at the native boundary.
	 * @return Folder The actual folder created by this copy, kept under a shared lock.
	 */
	public function create(Folder $parent, string $name, string $path, ?WriteVisibility $visibility, callable $recheckSource): Folder {
		return NodeAccess::mutate(function () use ($parent, $name, $path, $visibility, $recheckSource): Folder {
			$recheckSource();
			$id = 0;
			try {
				$folder = DestinationWrite::run($parent, $name, $visibility, fn (): Folder => $parent->newFolder($name),
					after: static function () use ($parent, $name, $visibility, &$id): void {
						$created = $parent->get($name);
						$visibility?->assertVisible($created);
						if ($created instanceof Folder) {
							$id = (int)$created->getId();
						}
					});
				$visibility?->assertVisible($folder);
				$folder->lock(ILockingProvider::LOCK_SHARED);
				$this->held[] = $folder;
				$current = $parent->get($name);
				if (!$current instanceof Folder || $id <= 0 || (int)$current->getId() !== $id) {
					throw new ToolFailure(CommonMessages::conflict());
				}
			} catch (\Throwable $e) {
				if ($id <= 0) {
					throw $e;
				}
				$failure = $e instanceof LockedException ? NodeAccess::lockFailure($e) : $e;
				$reason = $failure instanceof ToolFailure ? $failure->getMessage() : ReorganizationMessages::moveFailed();
				throw new ListedCopyDirectoryFailure($reason . ' ' . ReorganizationMessages::foldersCreatedBeforeFailure([$path]), 0, $e);
			}
			return $folder;
		}, $visibility);
	}

	/** Releases descendants before ancestors, also when a partially completed copy throws. */
	public function release(): void {
		foreach (array_reverse($this->held) as $folder) {
			try {
				$folder->unlock(ILockingProvider::LOCK_SHARED);
			} catch (\Throwable) {
				// Preserve the original result and still try to release every other lock.
			}
		}
		$this->held = [];
	}
}
