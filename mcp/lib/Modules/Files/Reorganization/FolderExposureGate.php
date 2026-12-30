<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\Files\Folder;
use OCP\Files\Node;

/**
 * D7: while a tag is excluded, a folder is not shared, copied or deleted, and changes directory only when its content is
 * proved. This gate uses metadata only. Callers check node visibility first (D6), then this gate, then recursive helpers.
 *
 * Why the proof runs inside the storage call ({@see \OCA\Mcp\Modules\Files\Integration\ExclusiveMoveWrapper}), from the
 * server code of Nextcloud 34.0.4 and 35.0.1, which is the same in every point below:
 * - Creating, uploading or moving something into a folder takes only a shared lock on each folder above it
 *   (View::lockFile). Only an exclusive lock on the source folder keeps new items out.
 * - View::rename holds the source exclusively only around its storage call. The `rename` signal runs before, with shared
 *   locks, so a child created and finished between the signal and the promotion would pass a check made there.
 * - A received share and a Team folder lock the path of the original storage, so what other people create is covered.
 *   A mount inside the folder has its own locks, and a mount root moves without any storage call: both are refused.
 * - Assigning a tag uses a database transaction and no file lock (SystemTagObjectMapper::assignTags), so the content is
 *   checked again after the move and a tag found then makes the receipt uncertain.
 *
 * Not covered: files written directly on the disk or by an app that bypasses View, `occ files:scan`, an app of the server
 * that changes mounts inside a rename hook, and a tag assigned after the last check.
 */
final class FolderExposureGate {
	public static function active(?VisibilityGuard $guard): bool {
		return $guard !== null && (!$guard->isConfigurationValid() || $guard->getHiddenTagIds() !== []);
	}

	public static function assertExposure(Node $node, ?VisibilityGuard $guard): void {
		if (NodeAccess::isFolder($node) && self::active($guard)) {
			throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\FilesMessages::folderExposureRefused());
		}
	}

	/**
	 * Whether a move takes a folder out of its directory while exclusions are active, so its content must be proved.
	 *
	 * A rename in place does not: both actual parents have the same positive canonical file id. A parent that is missing
	 * or has no id proves nothing and counts as a change.
	 *
	 * @param Folder $root the user's folder
	 * @param Node $source node about to move
	 * @param string $to destination path, user-relative
	 * @param VisibilityGuard|null $guard exclusion policy
	 * @return bool whether {@see FolderMoves} has to prove what is inside
	 */
	public static function changesParent(Folder $root, Node $source, string $to, ?VisibilityGuard $guard): bool {
		if (!NodeAccess::isFolder($source) || !self::active($guard)) {
			return false;
		}
		try {
			$parentPath = dirname(PathGuard::normalize($to));
			$targetParent = $parentPath === '/' ? $root : $root->get(ltrim($parentPath, '/'));
			// Above a mount root core lends the parent another storage's id; the guard resolves the real one.
			$sourceParent = $guard->parentOf($source);
			return !($targetParent instanceof Folder && $sourceParent instanceof Folder
				&& (int)$sourceParent->getId() > 0
				&& (int)$sourceParent->getId() === (int)$targetParent->getId());
		} catch (\Throwable) {
			return true;
		}
	}
}
