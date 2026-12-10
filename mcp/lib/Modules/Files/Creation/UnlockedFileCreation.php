<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Access\FileTypes\FileTypeGuard;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Modules\Files\Writing\FileWriteBoundary;
use OCA\Mcp\Platform\FileAccess\LockAwareWrite;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;
use Throwable;

/** Creates through the Nextcloud node API when the administrator has disabled native file locking. */
final class UnlockedFileCreation {
	/**
	 * @param FilesAccessGuard $visibility Existing visibility and policy checks.
	 * @param LockAwareWrite $locks User-facing Files locks, independent of transactional file locking.
	 * @param FileTypeGuard|null $fileTypes File type policy evaluator.
	 */
	public function __construct(
		private FilesAccessGuard $visibility,
		private LockAwareWrite $locks,
		private ?FileTypeGuard $fileTypes,
	) {
	}

	/**
	 * Creates an empty node as in 1.5.0 and checks its identity and ETag before writing the content.
	 *
	 * @param Folder $folder Resolved destination folder.
	 * @param string $name Validated basename.
	 * @param string|resource $content Bytes to write.
	 * @param string|null $userId Actor for user-facing Files locks.
	 * @param bool $asUser Whether the request runs as the actor.
	 * @param callable(Throwable): Throwable $onOpenFailure Reconciles a failed empty-node creation.
	 * @param callable(Throwable, File, ?int): FileCreationFailure $onAfterOpen Names the node left after a failed write.
	 * @return File The created file.
	 */
	public function create(
		Folder $folder,
		string $name,
		mixed $content,
		?string $userId,
		bool $asUser,
		callable $onOpenFailure,
		callable $onAfterOpen,
	): File {
		FileWriteBoundary::check($this->fileTypes, $name);
		if ($folder->nodeExists($name)) {
			throw new FileExists(CreationMessages::fileExists());
		}
		try {
			$file = NodeAccess::requireFile(NodeAccess::run(
				fn () => NodeAccess::mutate(fn () => $folder->newFile($name), $this->visibility),
			));
		} catch (InvalidPathException) {
			throw new ArgumentValidationException('Invalid argument: path', 'path', CreationMessages::newFileNameRule());
		} catch (Throwable $e) {
			throw $onOpenFailure($e);
		}

		try {
			$this->visibility->assertVisible($file);
		} catch (PolicyUnavailable $e) {
			throw $onAfterOpen($e, $file, null);
		}
		$id = null;
		try {
			$id = (int)$file->getId();
			$etag = (string)$file->getEtag();
			$size = (int)$file->getSize();
			$found = NodeAccess::requireFile($folder->get($name));
			$current = [(int)$found->getId(), (string)$found->getEtag(), (int)$found->getSize()];
		} catch (NotFoundException $e) {
			throw $e;
		} catch (Throwable $e) {
			throw $onAfterOpen($e, $file, $id);
		}
		if ($size !== 0 || $current !== [$id, $etag, 0]) {
			throw new FileExists(CreationMessages::fileExists());
		}
		if ($content === '') {
			return $found;
		}
		try {
			FileWriteBoundary::check($this->fileTypes, $found->getName());
			$put = static fn () => $found->putContent($content);
			NodeAccess::mutate(
				fn () => $userId === null ? $put() : $this->locks->run($put, $found, $userId, null, $asUser, false),
				$this->visibility,
			);
		} catch (Throwable $e) {
			throw $onAfterOpen($e, $found, $id);
		}
		return $found;
	}
}
