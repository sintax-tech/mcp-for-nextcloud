<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\PartialWriteFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\FileNameTaken;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCP\Files\Folder;
use OCP\Files\ForbiddenException;
use OCP\Files\Node;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotPermittedException;
use OCP\Lock\LockedException;

/** One move of a batch or of its undo: tells a refusal, which comes before the effect, from a failure that may have followed it. */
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
	 * @param bool $uncertain set when the item may have been moved, whole or in part
	 * @return Node the moved node
	 * @throws ToolFailure when the locks, the policy, the destination or the storage refuse it
	 */
	public function move(Folder $root, string $userId, Node $source, string $to, bool $crossStorage, FolderMoveOperation $folder, bool &$uncertain): Node {
		return NodeAccess::run(function () use ($root, $userId, $source, $to, $crossStorage, $folder, &$uncertain): Node {
			$asked = false;
			try {
				// Not an arrow function around it: that would keep its own copy of the mark.
				$move = function () use ($root, $source, $to, $folder, &$asked): Node {
					$asked = true;
					return $this->context->moveTo($root, $source, $to, $folder);
				};
				return $this->context->locked(fn (): Node => $this->context->policy()->write($source, $to, $move), $source, $userId);
			} catch (ToolFailure|PolicyUnavailable $e) {
				// Between storages a move is a copy and a removal, so only a taken name or a folder kept in place proves that nothing changed.
				$uncertain = $e instanceof PartialWriteFailure || ($asked && $crossStorage && !$e instanceof FileNameTaken && !$e instanceof FolderMoveRefused);
				throw $e;
			} catch (\Throwable $e) {
				$uncertain = $crossStorage || !($e instanceof LockedException || $e instanceof NotPermittedException
					|| $e instanceof ForbiddenException || $e instanceof NotEnoughSpaceException);
				throw $e;
			}
		});
	}
}
