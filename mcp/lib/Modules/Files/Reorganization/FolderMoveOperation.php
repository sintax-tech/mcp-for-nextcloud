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
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Files\Integration\ExclusiveFolderMove;
use OCA\Mcp\Modules\Files\Presentation\FolderMoveMessages;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;

/** One native move: proves the content under the exclusive lock, then again after it. Does nothing where D7 does not apply. */
final class FolderMoveOperation {
	/** Content proved under the lock, null until then and for a move that needs no proof. */
	private ?FolderContent $content = null;
	/** Items the locked check could read, and the one after the move too. */
	private int $limit = 0;

	/**
	 * @param ExclusiveFolderMove $native places the check under the native lock
	 * @param FolderContentScan $scan complete content check
	 * @param HiddenTagAssignments $assignments direct tags of the items by their recorded ids
	 * @param FilesAccessGuard|null $guard visibility policy, read again on each check
	 * @param FolderMoveApproval $approval what was approved, and the items the run may still read
	 * @param Folder $root the user's folder
	 * @param Folder|null $source folder to prove, null when the move needs no proof
	 * @param string $target absolute destination path
	 */
	public function __construct(private ExclusiveFolderMove $native, private FolderContentScan $scan,
		private HiddenTagAssignments $assignments, private ?FilesAccessGuard $guard, private FolderMoveApproval $approval,
		private Folder $root, private ?Folder $source, private string $target) {
	}

	/**
	 * @param callable(): Node $move the single native move
	 * @return Node the moved node
	 * @throws FolderMoveRefused before any change, when the content is not proved or not what was approved
	 */
	public function run(callable $move): Node {
		$source = $this->source;
		if ($source === null) {
			return $move();
		}
		$id = (int)$source->getId();
		return $this->native->run($source, $this->target, function () use ($source, $id): void {
			// The plan and the earlier checks of this request filled the caches before the lock.
			$this->guard?->clearCache();
			$this->limit = $this->approval->left();
			$content = $this->scan->read($this->locked($source, $id), $this->limit);
			$this->approval->spend($content->items());
			if (!$this->approval->accepts($id, $content, $this->guard)) {
				throw FolderMoveRefused::changed();
			}
			$this->content = $content;
		}, $move);
	}

	/**
	 * The folder the lock covers, read again by its path. A node keeps the metadata it was created with, and Nextcloud
	 * lists the children of the id in there: the node inspected before the lock would still show the content of a folder
	 * that another one replaced at the same path meanwhile.
	 *
	 * @param Folder $source node inspected before the lock
	 * @param int $id its file id
	 * @return Folder the same folder with current metadata
	 * @throws FolderMoveRefused when the path holds something else now
	 */
	private function locked(Folder $source, int $id): Folder {
		try {
			$current = $this->root->get(ltrim((string)$this->root->getRelativePath($source->getPath()), '/'));
		} catch (NotFoundException|NotPermittedException) {
			throw FolderMoveRefused::unproved();
		}
		return $current instanceof Folder && (int)$current->getId() === $id ? $current : throw FolderMoveRefused::unproved();
	}

	/**
	 * Assigning a tag takes no file lock in Nextcloud, so one that arrived during the move is only seen here. The ids
	 * read under the lock are asked too: a move between storages may give the items new ones.
	 *
	 * @param Node $moved the folder in its new place, already checked itself
	 * @return void
	 * @throws UncertainWriteFailure when it moved and its content is no longer proved; nothing is undone
	 */
	public function confirm(Node $moved): void {
		if ($this->content === null) {
			return;
		}
		$this->guard?->clearCache();
		try {
			$proved = $moved instanceof Folder
				&& $this->scan->read($moved, $this->limit)->items() >= $this->content->items()
				&& !$this->assignments->any($this->content->ids, $this->guard?->getHiddenTagIds() ?? []);
		} catch (PolicyUnavailable $failure) {
			throw $failure;
		} catch (\Throwable $failure) {
			throw new UncertainWriteFailure(FolderMoveMessages::unconfirmed(), 0, $failure);
		}
		if (!$proved) {
			throw new UncertainWriteFailure(FolderMoveMessages::unconfirmed());
		}
	}

	/** @return FolderContent|null what the locked check found, null for a move that needed none */
	public function content(): ?FolderContent {
		return $this->content;
	}
}
