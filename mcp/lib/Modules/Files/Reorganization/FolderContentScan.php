<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Access\Visibility\HiddenTagAssignments;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Lock\LockedException;

/**
 * Reads everything inside a folder and refuses it when one item is excluded or cannot be checked.
 *
 * The refusal has the same text for every cause, and that is all it promises. Not stopping at the first such item only
 * makes the position of the item harder to tell. The work and the time of a refusal still vary, with the content, with
 * what the visibility policy asks for each item and with what an earlier scan of the same call left in its caches.
 */
final class FolderContentScan {
	/**
	 * @param HiddenTagAssignments $assignments direct tags of an item by its id
	 * @param FilesAccessGuard|null $guard complete visibility policy of the operation; without one nothing can be proved
	 */
	public function __construct(private HiddenTagAssignments $assignments, private ?FilesAccessGuard $guard = null) {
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

	/** @param Folder $folder visible folder @param int $limit most items accepted @return FolderContent its items @throws FolderMoveRefused after reading them all, when one is not proved */
	private function walk(Folder $folder, int $limit): FolderContent {
		$ids = [];
		$proved = true;
		$pending = [[$folder, true]];
		while ($pending !== []) {
			[$current, $shown] = array_pop($pending);
			$children = $this->children($current);
			if ($children === null) {
				$proved = false;
				continue;
			}
			if (count($ids) + count($children) > $limit) {
				throw FolderMoveRefused::unproved($limit);
			}
			foreach ($children as $child) {
				$ids[] = $id = (int)$child->getId();
				$visible = $shown ? $this->guard->isVisible($child) : $this->askAnyway($id);
				$proved = $visible && $id > 0 && $child->isReadable() && $proved;
				if ($child instanceof Folder) {
					$pending[] = [$child, $visible];
				} elseif (NodeAccess::isFolder($child)) {
					$proved = false;
				}
			}
		}
		return $proved ? new FolderContent($ids) : throw FolderMoveRefused::unproved(count($ids));
	}

	/** Below an excluded folder the policy answers without a tag query. This one asks it all the same, as a best effort: a warm cache can still skip it. @param int $id file id @return false the item stays excluded */
	private function askAnyway(int $id): bool {
		$this->assignments->any([$id], $this->guard?->getHiddenTagIds() ?? []);
		return false;
	}

	/** @param Folder $folder folder to list @return list<Node>|null its children, null when they cannot all be known */
	private function children(Folder $folder): ?array {
		try {
			$children = $folder->isReadable() ? $folder->getDirectoryListing() : null;
			// Nextcloud lists a folder it never scanned as empty, with an unknown size.
			return $children === [] && $folder->getSize(false) < 0 ? null : $children;
		} catch (ToolFailure|PolicyUnavailable|LockedException $failure) {
			throw $failure;
		} catch (\Throwable) {
			return null;
		}
	}
}
