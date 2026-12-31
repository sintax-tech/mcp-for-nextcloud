<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\Files\File;
use OCP\Files\NotPermittedException;

/** SHA-256 of the current bytes of a file, read by stream. */
final class FileDigest {
	/** Static helper only. */
	private function __construct() {
	}

	/**
	 * @param File $file file to read
	 * @return string its SHA-256, in hexadecimal
	 * @throws NotPermittedException when the stream cannot be opened
	 * @throws ToolFailure when downloading this file is not allowed
	 */
	public static function sha256(File $file): string {
		return self::measure($file)['sha256'];
	}

	/**
	 * @param File $file file to read
	 * @param int|null $limit largest size expected, in bytes; one byte more is read, never the rest. Null reads all
	 * @return array{sha256: string, size: int} the SHA-256 and size of what was read; a size over the limit means the file is larger
	 * @throws NotPermittedException when the stream cannot be opened
	 * @throws ToolFailure when downloading this file is not allowed
	 */
	public static function measure(File $file, ?int $limit = null): array {
		DownloadPermission::assertAllowed($file);
		$stream = $file->fopen('r');
		if (!is_resource($stream)) {
			throw new NotPermittedException('File stream unavailable');
		}
		try {
			$hash = hash_init('sha256');
			$size = hash_update_stream($hash, $stream, $limit === null ? -1 : $limit + 1);
			DownloadPermission::assertAllowed($file);
			return ['sha256' => hash_final($hash), 'size' => $size];
		} finally {
			fclose($stream);
		}
	}
}
