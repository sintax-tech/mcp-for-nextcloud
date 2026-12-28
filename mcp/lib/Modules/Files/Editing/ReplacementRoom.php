<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Editing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCP\Files\File;
use OCP\Files\Folder;

/**
 * Refuses a replacement the storage has no room for, asked before it: afterwards a full quota looks like any other
 * failure. It is the rule of the quota wrapper of Nextcloud (Quota.php of 34.0.4 and 35.0.1): free_space() counts the
 * file being replaced as used and gives no credit for it, file_put_contents() refuses inline content unless it is
 * smaller than the free space, and a stream is cut at the free space after fopen('w') already emptied the file.
 */
final class ReplacementRoom {
	/** Static checks only. */
	private function __construct() {
	}

	/**
	 * @param File $file The file being replaced.
	 * @param string|resource $content The bytes, inline or a stream.
	 * @param int $size How many bytes they are.
	 * @param int $copy Bytes the pre-write copy still takes from the same storage.
	 * @return void
	 * @throws ToolFailure When the known free space cannot hold them.
	 */
	public static function assert(File $file, #[\SensitiveParameter] mixed $content, int $size, int $copy): void {
		try {
			$free = $file->getStorage()->free_space($file->getInternalPath());
		} catch (\Throwable) {
			return;
		}
		$needed = $size + $copy;
		if ((is_int($free) || is_float($free)) && $free >= 0 && (is_string($content) ? $needed >= $free : $needed > $free)) {
			throw new ToolFailure(CommonMessages::insufficientQuota());
		}
	}

	/**
	 * @param Folder $root Actor root, whose storage receives the copies.
	 * @param File $file The file being replaced.
	 * @return int Bytes its pre-write copy takes from the storage of the file: none when it is kept elsewhere.
	 */
	public static function copySize(Folder $root, File $file): int {
		return $root->getStorage()->getId() === $file->getStorage()->getId() ? max(0, (int)$file->getSize()) : 0;
	}
}
