<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Importing;

/**
 * A completed attachment download: the bytes in a rewound PHP temporary stream, their count and their SHA-256. The
 * stream is the only copy; {@see self::close()} releases it, and PHP deletes its temporary file then.
 */
final class DownloadedAttachment {
	/**
	 * @param resource $stream the bytes, rewound
	 * @param int $size how many bytes were received
	 * @param string $sha256 SHA-256 of those bytes, in hexadecimal
	 */
	public function __construct(private $stream, public readonly int $size, public readonly string $sha256) {
	}

	/** @return resource the bytes, for one write */
	public function stream() {
		return $this->stream;
	}

	/** @return void the temporary stream is closed; calling it again does nothing */
	public function close(): void {
		if (is_resource($this->stream)) {
			fclose($this->stream);
		}
	}
}
