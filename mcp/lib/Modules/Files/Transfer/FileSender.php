<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Transfer;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Hashing\HashableFile;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCA\Mcp\Modules\Files\Presentation\TransferMessages;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Storage\ISharedStorage;
use OCP\Share\IShare;

/**
 * Reads the exact bytes of one visible file for whatever channel delivers them. The file is admitted on every alias,
 * refused over the limit before it is opened, read through one bounded stream, and admitted again with the gate's
 * caches dropped: when its id, ETag, modification time or size changed meanwhile, no bytes are handed out. A share
 * that does not allow downloads is refused, as the Nextcloud download itself refuses it.
 */
final class FileSender {
	/**
	 * @param FilesCallContext $context scope admission, actor root and native error mapping
	 * @param HashableFile $files the file behind the Files gate on its path and every alias
	 */
	public function __construct(private FilesCallContext $context, private HashableFile $files) {
	}

	/**
	 * @param string $userId authenticated caller
	 * @param string $path path of the file
	 * @param int $limit largest size delivered, in bytes
	 * @return array{path:string, bytes:string, size:int, etag:string, mimeType:string, sha256:string} the content and its identity
	 * @throws ToolFailure when the file is refused, over the limit, unreadable or changed during the read
	 */
	public function read(string $userId, string $path, int $limit): array {
		return $this->context->run($userId, function (Folder $root) use ($path, $limit): array {
			$path = PathGuard::normalize($path);
			$file = $this->files->get($root, $path);
			self::assertDownloadable($file);
			$before = self::state($file);
			if ($before['size'] > $limit) {
				throw new ToolFailure(TransferMessages::tooLargeToSend($before['size'], $limit));
			}
			$bytes = self::content($file, $before['size']);
			$after = $this->files->fresh($root, $path);
			self::assertDownloadable($after);
			if (strlen($bytes) !== $before['size'] || self::state($after) !== $before) {
				throw new ToolFailure(TransferMessages::changedDuringRead());
			}
			return ['path' => $path, 'bytes' => $bytes, 'size' => $before['size'], 'etag' => $before['etag'],
				'mimeType' => (string)$file->getMimetype() ?: 'application/octet-stream', 'sha256' => hash('sha256', $bytes)];
		});
	}

	/**
	 * @param File $file the admitted file
	 * @param int $size admitted size, in bytes
	 * @return string its content, at most one byte over that size, which already tells that it grew
	 * @throws ToolFailure when it cannot be opened or read
	 */
	private static function content(File $file, int $size): string {
		$stream = $file->fopen('r');
		if (!is_resource($stream)) {
			throw new ToolFailure(ReadingMessages::openFailed());
		}
		try {
			$bytes = stream_get_contents($stream, $size + 1);
		} finally {
			fclose($stream);
		}
		return $bytes === false ? throw new ToolFailure(ReadingMessages::readFailed()) : $bytes;
	}

	/**
	 * @param File $file one resolution of the file
	 * @return void
	 * @throws ToolFailure when it came through a share that turned downloads off or cannot be read
	 */
	private static function assertDownloadable(File $file): void {
		$storage = $file->getStorage();
		if (!$storage->instanceOfStorage(ISharedStorage::class)) {
			return;
		}
		// The storage is a wrapper that forwards getShare() to the share it wraps, as the Nextcloud WebDAV nodes read it.
		$share = is_callable([$storage, 'getShare']) ? $storage->getShare() : null;
		if (!$share instanceof IShare || $share->getAttributes()?->getAttribute('permissions', 'download') === false) {
			throw new ToolFailure(TransferMessages::downloadNotAllowed());
		}
	}

	/**
	 * @param File $file one resolution of the file
	 * @return array{id:int, etag:string, mtime:int, size:int} what must not change while the content is read
	 */
	private static function state(File $file): array {
		return ['id' => (int)$file->getId(), 'etag' => (string)$file->getEtag(), 'mtime' => (int)$file->getMTime(), 'size' => (int)$file->getSize()];
	}
}
