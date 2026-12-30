<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCP\Files\Folder;
use OCP\Lock\LockedException;

/** Reads everything inside a folder and refuses as soon as one item is excluded or cannot be checked. */
final class FolderContentScan {
	/** @param FilesAccessGuard|null $guard complete visibility policy of the operation; without one nothing can be proved */
	public function __construct(private ?FilesAccessGuard $guard = null) {
	}

	/**
	 * @param Folder $folder folder already admitted for the operation
	 * @param int $limit most items accepted inside
	 * @return FolderContent its items, all visible and readable
	 * @throws FolderMoveRefused with one message for an excluded item, an unreadable one and too many of them
	 * @throws LockedException when another operation holds the folder
	 */
	public function read(Folder $folder, int $limit): FolderContent {
		if ($this->guard === null || !$this->guard->isVisible($folder)) {
			throw FolderMoveRefused::hidden();
		}
		try {
			return $this->walk($folder, $limit);
		} catch (ToolFailure|PolicyUnavailable|LockedException $failure) {
			throw $failure;
		} catch (\Throwable) {
			throw FolderMoveRefused::unproved();
		}
	}

	/** @param Folder $folder visible folder @param int $limit most items accepted @return FolderContent its items @throws FolderMoveRefused at the first item that is not proved */
	private function walk(Folder $folder, int $limit): FolderContent {
		$ids = [];
		$pending = [$folder];
		while ($pending !== []) {
			$current = array_pop($pending);
			$children = $current->isReadable() ? $current->getDirectoryListing() : throw FolderMoveRefused::unproved();
			// Nextcloud lists a folder it never scanned as empty, with an unknown size.
			if (count($ids) + count($children) > $limit || ($children === [] && $current->getSize(false) < 0)) {
				throw FolderMoveRefused::unproved();
			}
			foreach ($children as $child) {
				$id = (int)$child->getId();
				if ($id <= 0 || !$child->isReadable() || !$this->guard->isVisible($child)) {
					throw FolderMoveRefused::unproved();
				}
				$ids[] = $id;
				if (NodeAccess::isFolder($child)) {
					$pending[] = $child instanceof Folder ? $child : throw FolderMoveRefused::unproved();
				}
			}
		}
		return new FolderContent($ids);
	}
}
