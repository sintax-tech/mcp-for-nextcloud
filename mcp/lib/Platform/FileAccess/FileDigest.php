<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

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
	 */
	public static function sha256(File $file): string {
		$stream = $file->fopen('r');
		if (!is_resource($stream)) {
			throw new NotPermittedException('File stream unavailable');
		}
		try {
			$hash = hash_init('sha256');
			hash_update_stream($hash, $stream);
			return hash_final($hash);
		} finally {
			fclose($stream);
		}
	}
}
