<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Integration;

use OCA\Mcp\Access\FileTypes\FileTypeGuard;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Collectives\Presentation\AttachmentMessages;
use OCA\Mcp\Platform\FileAccess\{ActorRoot, CommonMessages, ExclusiveLocking, FileNameTaken, LockAwareWrite, NewFileDestination};
use OCP\Files\{File, Folder, IFilenameValidator, InvalidPathException, NotFoundException, NotPermittedException};
use OCP\IConfig;
use OCP\Lock\{ILockingProvider, LockedException};

/**
 * Resolves the directory that Collectives AttachmentService lists beside a page. Its upload method automatically
 * renames a collision, so creation uses the protected Files sink with the exact planned native name instead.
 */
final class PageAttachments {
	/**
	 * @param ActorRoot $roots canonical actor root
	 * @param FilesAccessGuard $visibility Files scope, Guests and native node exclusions
	 * @param FileTypeGuard $types write policy for the final name
	 * @param IFilenameValidator $names Nextcloud basename rules
	 * @param NewFileDestination $destination protected exact-name Files creation and read-back
	 * @param IConfig $config system-level transactional file locking setting
	 * @param ILockingProvider $locking server locking provider
	 * @param LockAwareWrite $locks user-facing file locks
	 */
	public function __construct(
		private ActorRoot $roots,
		private FilesAccessGuard $visibility,
		private FileTypeGuard $types,
		private IFilenameValidator $names,
		private NewFileDestination $destination,
		private IConfig $config,
		private ILockingProvider $locking,
		private LockAwareWrite $locks,
	) {
	}

	/**
	 * @param string $uid authenticated actor
	 * @param File $page admitted page in the actor's mount
	 * @param string $name requested basename
	 * @param array{int,?int,string}|null $approved {@see self::identity()} the destination must still have, compared before anything inside the folder
	 * @return array{parent:Folder,folder:?Folder,directory:string,path:string,name:string} free destination and its nearest existing folder
	 * @throws AttachmentTargetChanged when it is not the approved one
	 */
	public function inspect(string $uid, File $page, string $name, ?array $approved = null): array {
		$this->visibility->clearCache();
		$this->visibility->assertScopeReadable();
		$this->visibility->assertVisible($page);
		$parent = $page->getParent();
		$this->visibility->assertVisible($parent);
		if (!$page->isUpdateable()) {
			throw new ToolFailure(CommonMessages::notFound());
		}
		$this->locks->assertWritable($page, $uid);

		try {
			if ($name === '' || str_starts_with($name, '.') || str_contains($name, '/') || str_contains($name, '\\')
				|| preg_match('/[\p{Cc}\p{Cf}]/u', $name) !== 0) {
				throw new InvalidPathException();
			}
			$this->names->validateFilename($name);
		} catch (InvalidPathException) {
			throw new ArgumentValidationException('Invalid argument: name', 'name', AttachmentMessages::invalidName());
		}

		$directory = '.attachments.' . $page->getId();
		$folder = null;
		if ($parent->nodeExists($directory)) {
			$folder = $parent->get($directory);
			if (!$folder instanceof Folder || $folder->getMountPoint()->getMountPoint() !== $parent->getMountPoint()->getMountPoint()) {
				throw new ToolFailure(CommonMessages::notFound());
			}
			$this->visibility->assertVisible($folder);
		}
		$relative = $this->roots->get($uid)->getRelativePath($parent->getPath());
		if (!is_string($relative)) {
			throw new ToolFailure(CommonMessages::notFound());
		}
		$path = '/' . ltrim(rtrim($relative, '/') . '/' . $directory . '/' . $name, '/');
		$target = ['parent' => $parent, 'folder' => $folder, 'directory' => $directory, 'path' => $path, 'name' => $name];
		if ($approved !== null && self::identity($target) !== $approved) {
			throw new AttachmentTargetChanged();
		}
		$this->types->assertWritableName($name);
		$this->assertCreatable($folder ?? $parent);
		if ($folder !== null) {
			try {
				$this->destination->inspect($uid, $path);
			} catch (FileNameTaken) {
				throw new FileNameTaken(AttachmentMessages::nameTaken());
			}
		}
		return $target;
	}

	/**
	 * @param string $uid authenticated actor
	 * @param File $page admitted page in the actor's mount
	 * @param array{parent:Folder,folder:?Folder,directory:string,path:string,name:string} $target approved destination
	 * @param string $bytes revalidated source content
	 * @param string $pageEtag approved page revision
	 * @param \Closure(): void $admit last look at the source under the page lock, right before Nextcloud is asked for the folder or the file; it throws to refuse
	 * @return array<string,mixed> attachment receipt, with Markdown and the id of the copy only after verified creation
	 */
	public function create(string $uid, File $page, array $target, string $bytes, string $pageEtag, \Closure $admit): array {
		return $this->underPage($page, function () use ($uid, $page, $target, $bytes, $pageEtag, $admit): array {
			$current = $this->unchanged($uid, $page, $target, $pageEtag);
			if ($current['folder'] === null) {
				$admit();
			}
			$folder = $current['folder'] ?? AttachmentFolder::make($current, $this->visibility);
			$copy = function () use ($uid, $folder, $current, $bytes, $admit): array {
				$this->assertCreatable($folder);
				$admit();
				return $this->write($uid, $folder, $current['path'], $current['name'], $current['directory'], $bytes);
			};
			// A folder made just now stays, whatever refuses the file.
			return $current['folder'] === null ? UncertainWriteFailure::after($copy) : $copy();
		});
	}

	/**
	 * Creates only the attachment folder, for a caller that then writes several files into that exact folder.
	 *
	 * @param string $uid authenticated actor
	 * @param File $page admitted page in the actor's mount
	 * @param array{parent:Folder,folder:?Folder,directory:string,path:string,name:string} $target approved destination, without a folder
	 * @param string $pageEtag approved page revision
	 * @param \Closure(): void $admit last look at the source under the page lock, right before Nextcloud is asked for the folder; it throws to refuse
	 * @return int id of the folder this call created
	 * @throws AttachmentTargetChanged when the page changed or somebody else created the folder; nothing was written
	 * @throws AttachmentFolderUnconfirmed when the folder may exist and could not be confirmed
	 */
	public function createFolder(string $uid, File $page, array $target, string $pageEtag, \Closure $admit): int {
		return $this->underPage($page, function () use ($uid, $page, $target, $pageEtag, $admit): int {
			$current = $this->unchanged($uid, $page, $target, $pageEtag);
			if ($current['folder'] !== null) {
				throw new AttachmentTargetChanged();
			}
			$admit();
			try {
				return (int)AttachmentFolder::make($current, $this->visibility)->getId();
			} catch (AttachmentTargetChanged|LockedException $refused) {
				throw $refused;
			} catch (ToolFailure $failure) {
				// Nextcloud refused the folder itself; any other failure comes after the request.
				throw $failure->getMessage() === AttachmentMessages::destinationReadOnly() ? $failure : new AttachmentFolderUnconfirmed();
			} catch (\Throwable) {
				throw new AttachmentFolderUnconfirmed();
			}
		});
	}

	/** @param array{parent:Folder,folder:?Folder} $target admitted destination @param int $bytes still to write @return bool whether a known quota has room */
	public static function hasRoom(array $target, int $bytes): bool {
		$free = ($target['folder'] ?? $target['parent'])->getFreeSpace();
		// A negative value means unknown or unlimited; the protected creation checks again under its lock.
		return $free < 0 || $bytes <= $free;
	}

	/**
	 * Looks at the copies of a finished call again: a name proves nothing, since another file may have taken it.
	 *
	 * @param File $page page of the copies, read now
	 * @param array<int, array{name:string,fileId:int}> $copies verified copies by item
	 * @return array{hidden:list<int>,replaced:list<int>} items whose copy, or whose folder, is hidden or gone, and items whose name belongs to another file now
	 * @throws ToolFailure when the page itself may not be shown
	 */
	public function review(File $page, array $copies): array {
		$this->visibility->clearCache();
		$this->visibility->assertScopeReadable();
		$this->visibility->assertVisible($page);
		$parent = $page->getParent();
		$this->visibility->assertVisible($parent);
		$review = ['hidden' => [], 'replaced' => []];
		foreach ($copies as $index => ['name' => $name, 'fileId' => $id]) {
			try {
				$folder = $parent->get('.attachments.' . $page->getId());
				$this->visibility->assertVisible($folder);
				$copy = $folder->get($name);
				if ((int)$copy->getId() !== $id) {
					$review['replaced'][] = $index;
					continue;
				}
				$this->visibility->assertVisible($copy);
			} catch (\Throwable) {
				$review['hidden'][] = $index;
			}
		}
		return $review;
	}

	/**
	 * @template T
	 * @param File $page page kept unchanged by other writers meanwhile
	 * @param \Closure(): T $action work under the shared page lock
	 * @return T
	 */
	private function underPage(File $page, \Closure $action): mixed {
		$page->lock(ILockingProvider::LOCK_SHARED);
		try {
			return $action();
		} finally {
			$page->unlock(ILockingProvider::LOCK_SHARED);
		}
	}

	/**
	 * A node keeps the ETag it was loaded with, so the page is looked up again now that its lock is held.
	 *
	 * @param string $uid authenticated actor
	 * @param File $page admitted page, already locked
	 * @param array{parent:Folder,folder:?Folder,directory:string,path:string,name:string} $target approved destination
	 * @param string $pageEtag approved page revision
	 * @return array{parent:Folder,folder:?Folder,directory:string,path:string,name:string} the same destination, inspected again
	 * @throws AttachmentTargetChanged when it is no longer the approved one
	 */
	private function unchanged(string $uid, File $page, array $target, string $pageEtag): array {
		try {
			$locked = $page->getParent()->get($page->getName());
		} catch (NotFoundException|NotPermittedException) {
			throw new AttachmentTargetChanged();
		}
		if (!$locked instanceof File || $locked->getId() !== $page->getId() || (string)$locked->getEtag() !== $pageEtag) {
			throw new AttachmentTargetChanged();
		}
		try {
			return $this->inspect($uid, $locked, $target['name'], self::identity($target));
		} catch (ToolFailure $failure) {
			throw $failure->getMessage() === CommonMessages::notFound() ? new AttachmentTargetChanged() : $failure;
		}
	}

	/** @param array{parent:Folder,folder:?Folder,path:string} $target admitted destination @return array{int,?int,string} its native parent, attachment folder when present, and actor-relative location */
	public static function identity(array $target): array {
		return [$target['parent']->getId(), $target['folder']?->getId(), $target['path']];
	}

	/**
	 * @param string $uid authenticated actor
	 * @param Folder $folder visible native attachment folder
	 * @param string $path validated absolute actor-relative path
	 * @param string $name validated basename
	 * @param string $directory native relative attachment folder
	 * @param string $bytes source bytes
	 * @return array<string,mixed> attachment receipt or uncertain outcome
	 */
	private function write(string $uid, Folder $folder, string $path, string $name, string $directory, string $bytes): array {
		try {
			$receipt = $this->destination->create($uid, $path, $bytes, true, (int)$folder->getId());
		} catch (FileNameTaken) {
			throw new FileNameTaken(AttachmentMessages::nameTaken());
		} catch (ToolFailure $failure) {
			if ($failure->getMessage() === CommonMessages::forbidden()) {
				throw new ToolFailure(AttachmentMessages::destinationReadOnly());
			}
			throw $failure;
		}
		if (($receipt['verified'] ?? false) !== true) {
			return ['status' => ($receipt['outcome'] ?? null) === 'created' ? 'created' : 'uncertain', 'verified' => false]
				+ array_intersect_key($receipt, array_flip(['message', 'path', 'name']))
				+ ['message' => AttachmentMessages::uncertain()];
		}
		try {
			$node = $folder->get($name);
		} catch (NotFoundException) {
			return ['status' => 'uncertain', 'verified' => false, 'message' => AttachmentMessages::uncertain()];
		}
		AttachmentFolder::assertShown($this->visibility, $node);
		if (!$node instanceof File || $node->getId() !== $receipt['fileId'] || $node->getEtag() !== $receipt['etag']) {
			return ['status' => 'uncertain', 'verified' => false, 'message' => AttachmentMessages::uncertain()];
		}
		$mime = $node->getMimeType();
		return ['status' => 'applied', 'verified' => true, 'fileId' => (int)$node->getId(), 'name' => $node->getName(), 'size' => $node->getSize(), 'mimetype' => $mime,
			'markdown' => AttachmentMessages::markdown($directory, $name)];
	}

	/** @param Folder $folder prospective destination @throws ToolFailure if creation or exclusive locking is unavailable */
	private function assertCreatable(Folder $folder): void {
		if (!$folder->isCreatable()) {
			throw new ToolFailure(AttachmentMessages::destinationReadOnly());
		}
		$storage = $folder->getStorage();
		if (!ExclusiveLocking::available($this->config, $this->locking, $storage)) {
			throw new ToolFailure(AttachmentMessages::lockingRequired());
		}
	}
}
