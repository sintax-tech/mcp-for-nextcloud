<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Integration;

use OCA\Mcp\Access\FileTypes\FileTypeGuard;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Collectives\Presentation\AttachmentMessages;
use OCA\Mcp\Platform\FileAccess\{ActorRoot, CommonMessages, ExclusiveLocking, FileNameTaken, LockAwareWrite, NewFileDestination, NodeAccess};
use OCP\Files\{File, Folder, IFilenameValidator, InvalidPathException, NotFoundException, NotPermittedException};
use OCP\IConfig;
use OCP\Lock\ILockingProvider;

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
	 * @return array{parent:Folder,folder:?Folder,directory:string,path:string,name:string} free destination and its nearest existing folder
	 */
	public function inspect(string $uid, File $page, string $name): array {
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
		$this->types->assertWritableName($name);
		$this->assertCreatable($folder ?? $parent);
		$relative = $this->roots->get($uid)->getRelativePath($parent->getPath());
		if (!is_string($relative)) {
			throw new ToolFailure(CommonMessages::notFound());
		}
		$path = '/' . ltrim(rtrim($relative, '/') . '/' . $directory . '/' . $name, '/');
		if ($folder !== null) {
			try {
				$this->destination->inspect($uid, $path);
			} catch (FileNameTaken) {
				throw new ToolFailure(AttachmentMessages::nameTaken());
			}
		}
		return ['parent' => $parent, 'folder' => $folder, 'directory' => $directory, 'path' => $path, 'name' => $name];
	}

	/**
	 * @param string $uid authenticated actor
	 * @param File $page admitted page in the actor's mount
	 * @param array{parent:Folder,folder:?Folder,directory:string,path:string,name:string} $target approved destination
	 * @param string $bytes revalidated source content
	 * @param string $pageEtag approved page revision
	 * @return array<string,mixed> attachment receipt, with Markdown only after verified creation
	 */
	public function create(string $uid, File $page, array $target, string $bytes, string $pageEtag): array {
		$page->lock(ILockingProvider::LOCK_SHARED);
		try {
			$current = $this->inspect($uid, $page, $target['name']);
			if ((string)$page->getEtag() !== $pageEtag || self::identity($current) !== self::identity($target)) {
				throw new ToolFailure(CommonMessages::notFound());
			}
			$folder = $current['folder'];
			if ($folder === null) {
				try {
					$folder = NodeAccess::mutate(
						fn (): Folder => $current['parent']->newFolder($current['directory']),
						$this->visibility,
					);
				} catch (NotPermittedException) {
					throw new ToolFailure(AttachmentMessages::destinationReadOnly());
				}
				$this->visibility->clearCache();
				$this->visibility->assertVisible($folder);
			}
			return $this->write($uid, $folder, $current['path'], $current['name'], $current['directory'], $bytes);
		} finally {
			$page->unlock(ILockingProvider::LOCK_SHARED);
		}
	}

	/**
	 * @param array{parent:Folder,folder:?Folder,path:string} $target admitted destination
	 * @return array{int,?int,string} its native parent, attachment folder when present, and actor-relative location
	 */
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
		$this->assertCreatable($folder);
		try {
			$receipt = $this->destination->create($uid, $path, $bytes, true, (int)$folder->getId());
		} catch (FileNameTaken) {
			throw new ToolFailure(AttachmentMessages::nameTaken());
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
		$this->visibility->clearCache();
		$this->visibility->assertVisible($node);
		if (!$node instanceof File || $node->getId() !== $receipt['fileId'] || $node->getEtag() !== $receipt['etag']) {
			return ['status' => 'uncertain', 'verified' => false, 'message' => AttachmentMessages::uncertain()];
		}
		$mime = $node->getMimeType();
		return ['status' => 'applied', 'verified' => true, 'name' => $node->getName(), 'size' => $node->getSize(), 'mimetype' => $mime,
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
