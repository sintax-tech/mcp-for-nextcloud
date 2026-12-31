<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Mcp\Tools\Results\PartialWriteFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\FileNameTaken;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCP\Files\Folder;
use OCP\Files\Node;

/**
 * One move of a batch or of its undo: tells a refusal, which comes before the effect, from a failure that may have followed it.
 *
 * The type of an exception does not tell them apart. Nextcloud runs listeners after the storage moved the item, and any
 * of them can fail with the same lock or permission exception that refuses a move. What counts is whether the native move
 * was asked for, and then what both paths hold.
 */
final class MoveAttempt {
	/** @param CopyMoveContext $context native inspection, policy and locking services */
	public function __construct(private CopyMoveContext $context) {
	}

	/**
	 * @param Folder $root the user's folder
	 * @param string $userId authenticated user
	 * @param Node $source the item, checked right before
	 * @param string $to destination path, user-relative
	 * @param bool $crossStorage whether the move copies to another storage and removes the original
	 * @param FolderMoveOperation $folder content proof of a folder that changes directory
	 * @param bool $uncertain set on a failure: whether the item may have been moved, whole or in part
	 * @return Node the moved node
	 * @throws ToolFailure when the locks, the policy, the destination or the storage refuse it
	 */
	public function move(Folder $root, string $userId, Node $source, string $to, bool $crossStorage, FolderMoveOperation $folder, bool &$uncertain): Node {
		return NodeAccess::run(function () use ($root, $userId, $source, $to, $crossStorage, $folder, &$uncertain): Node {
			$asked = false;
			$id = (int)$source->getId();
			$from = $root->getRelativePath($source->getPath()) ?? '';
			try {
				// Not an arrow function around it: that would keep its own copy of the mark.
				$move = function () use ($root, $source, $to, $folder, &$asked): Node {
					$asked = true;
					return $this->context->moveTo($root, $source, $to, $folder);
				};
				return $this->context->locked(fn (): Node => $this->context->policy()->write($source, $to, $move), $source, $userId);
			} catch (\Throwable $e) {
				// Both are only thrown before the effect. Between storages a move is a copy and a removal, so there nothing else proves that nothing changed.
				$before = !$asked || $e instanceof FileNameTaken || $e instanceof FolderMoveRefused;
				$uncertain = $e instanceof PartialWriteFailure || (!$before && ($crossStorage || !self::kept($root, $from, $to, $id)));
				throw $e;
			}
		});
	}

	/**
	 * Asks the file cache and the storages about both paths of a failed move within one storage. Nextcloud updates the
	 * cache after the storage, so the cache alone could still show the item where it was.
	 *
	 * @param Folder $root the user's folder
	 * @param string $from source path, user-relative
	 * @param string $to destination path, user-relative
	 * @param int $id file id before the move
	 * @return bool whether the item is where it was and nothing is at the destination; false when that cannot be read
	 */
	public static function kept(Folder $root, string $from, string $to, int $id): bool {
		try {
			$source = $root->get(ltrim($from, '/'));
			if ((int)$source->getId() !== $id || !$source->getStorage()->file_exists($source->getInternalPath()) || $root->nodeExists(ltrim($to, '/'))) {
				return false;
			}
			$parent = dirname('/' . ltrim($to, '/'));
			$parent = $parent === '/' ? $root : $root->get(ltrim($parent, '/'));
			return !$parent->getStorage()->file_exists(ltrim($parent->getInternalPath() . '/' . basename($to), '/'));
		} catch (\Throwable) {
			return false;
		}
	}
}
