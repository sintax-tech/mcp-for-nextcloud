<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Platform\FileAccess;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\Files\File;

/**
 * Overwrites a file of another module only while it still holds the bytes the caller read; implemented by Files with
 * the same check as files_edit. It makes no pre-write copy and checks no grant, scope, type or files_lock lock: those
 * stay with the caller.
 */
interface ContentOverwrite {
	/**
	 * @param File $file the file a plan or a call would overwrite
	 * @return void
	 * @throws ToolFailure when the server has no native locking for it, so nothing could be compared safely
	 */
	public function assertLocking(File $file): void;

	/**
	 * @param string $userId authenticated actor
	 * @param File $file the file to overwrite, as resolved when it was read
	 * @param array{sha256: string, size: int}|null $read what {@see FileDigest} found in the bytes the new content replaces; null when
	 *   they may not be read ({@see DownloadPermission}), and the ETag, size and modification time are compared instead
	 * @param string $content the new bytes
	 * @return void
	 * @throws OverwriteRefused when the file is no longer the one read; nothing was written
	 * @throws OverwriteUnconfirmed when the server wrote without the check
	 */
	public function overwrite(string $userId, File $file, ?array $read, string $content): void;
}
