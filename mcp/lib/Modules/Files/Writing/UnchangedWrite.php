<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Writing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\FileDigest;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;

/**
 * Overwrites a file only while it is still the one that was read: same id, ETag and bytes, resolved again right before
 * the write and once more under the server's lock ({@see PreWriteCheck}). The bytes are compared because Nextcloud keeps
 * the ETag of a file written twice in the same second (Scanner::scanFile() reuses it while the storage mtime is equal).
 * A change made meanwhile, for instance while the pre-write copy was taken, is a conflict and never overwritten.
 */
final class UnchangedWrite {
	/** @param PreWriteCheck $lock the check inside the server's write */
	public function __construct(private PreWriteCheck $lock) {
	}

	/**
	 * @param Folder $root actor root
	 * @param string $path normalized actor-relative path
	 * @param File $file the file to overwrite
	 * @param array{fileId:int, etag:string, sha256:string} $expected the file as read before the pre-write copy
	 * @param string|resource $content the bytes, inline or a rewound stream
	 * @return void
	 * @throws ToolFailure a conflict, when the file is not the expected one anymore; nothing was written
	 */
	public function put(Folder $root, string $path, File $file, array $expected, mixed $content): void {
		$changed = false;
		$check = static function () use ($root, $path, $expected, &$changed): bool {
			// Refused as changed unless the comparison completes ({@see PreWriteCheck::beforeWrite()}).
			$changed = true;
			return !($changed = !self::same($root, $path, $expected));
		};
		if (!$check()) {
			throw new ToolFailure(CommonMessages::conflict());
		}
		try {
			$this->lock->during($path, $check, static fn () => $file->putContent($content));
		} catch (\Throwable $e) {
			throw $changed ? new ToolFailure(CommonMessages::conflict()) : $e;
		}
		// A vetoed string write returns without an error.
		if ($changed) {
			throw new ToolFailure(CommonMessages::conflict());
		}
	}

	/**
	 * @param Folder $root actor root
	 * @param string $path normalized actor-relative path
	 * @param array{fileId:int, etag:string, sha256:string} $expected the file as read before
	 * @return bool whether the path still holds that file with that ETag and those bytes; the node is resolved again, never reused
	 */
	private static function same(Folder $root, string $path, array $expected): bool {
		try {
			$node = $root->get(ltrim($path, '/'));
			return $node instanceof File && (int)$node->getId() === $expected['fileId'] && (string)$node->getEtag() === $expected['etag']
				&& hash_equals($expected['sha256'], FileDigest::sha256($node));
		} catch (NotFoundException) {
			return false;
		}
	}
}
