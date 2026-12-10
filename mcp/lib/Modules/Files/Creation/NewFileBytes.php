<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Creation;

use InvalidArgumentException;
use OCA\Mcp\Access\FileTypes\FileTypeGuard;
use OCA\Mcp\Modules\Files\Writing\FileWriteBoundary;
use OCP\Files\Folder;
use OCP\Files\NotEnoughSpaceException;
use RuntimeException;

/**
 * The bytes of a new file, copied into the handle its storage opened, in bounded chunks: a stream source is never
 * read whole into memory. The type policy is asked again right before the first byte; a write the storage cuts
 * short is a full quota when the folder has no room left for the rest, and a plain write failure otherwise.
 */
final class NewFileBytes {
	/** Bytes read from a stream source and written per call. */
	public const CHUNK_BYTES = 65536;

	/** Static helpers only. */
	private function __construct() {
	}

	/**
	 * Writes the content into the open handle.
	 *
	 * @param resource $handle what storage->fopen('w') returned
	 * @param string|resource $content the bytes, or a readable stream of them; '' writes nothing
	 * @param Folder $folder destination folder, asked for its free space when a write comes up short
	 * @param FileTypeGuard|null $fileTypes type policy checked before the first byte
	 * @param string $name basename of the new file
	 * @return int bytes written
	 * @throws NotEnoughSpaceException when the storage stops for lack of room
	 * @throws RuntimeException when the source cannot be read or the storage stops for another reason
	 */
	public static function write(mixed $handle, mixed $content, Folder $folder, ?FileTypeGuard $fileTypes, string $name): int {
		if (is_string($content)) {
			if ($content === '') {
				return 0;
			}
			FileWriteBoundary::check($fileTypes, $name);
			return self::writeChunks($handle, $content, $folder, 0);
		}
		if (!is_resource($content)) {
			throw new InvalidArgumentException('Unsupported file content type.');
		}
		$written = 0;
		$checked = false;
		while (!feof($content)) {
			$chunk = fread($content, self::CHUNK_BYTES);
			if ($chunk === false) {
				throw new RuntimeException('Failed to read new file content stream.');
			}
			if ($chunk === '') {
				continue;
			}
			if (!$checked) {
				FileWriteBoundary::check($fileTypes, $name);
				$checked = true;
			}
			$written = self::writeChunks($handle, $chunk, $folder, $written);
		}
		return $written;
	}

	/**
	 * The size the content will have, when it can be told before writing.
	 *
	 * @param string|resource $content the bytes or a stream of them
	 * @return int|null the length of a string or the size of a stream that reports one; null otherwise
	 */
	public static function expectedSize(mixed $content): ?int {
		if (is_string($content)) {
			return strlen($content);
		}
		$stat = is_resource($content) ? fstat($content) : false;
		return is_array($stat) && isset($stat['size']) && $stat['size'] >= 0 ? (int)$stat['size'] : null;
	}

	/**
	 * Whether a known free space cannot hold the bytes still needed.
	 *
	 * @param mixed $free what Folder::getFreeSpace() answered; a negative value means unknown or unlimited
	 * @param int|null $needed bytes still to write; null when unknown
	 * @return bool true only when both are known and the bytes do not fit
	 */
	public static function quotaExceeded(mixed $free, ?int $needed): bool {
		return (is_int($free) || is_float($free)) && $free >= 0 && $needed !== null && $needed > $free;
	}

	/**
	 * @param resource $handle the open storage handle
	 * @param string $bytes the bytes to write
	 * @param Folder $folder destination folder, asked for its free space when a write comes up short
	 * @param int $written bytes already written before these
	 * @return int bytes written in total
	 */
	private static function writeChunks(mixed $handle, string $bytes, Folder $folder, int $written): int {
		$length = strlen($bytes);
		$offset = 0;
		while ($offset < $length) {
			$count = fwrite($handle, substr($bytes, $offset, self::CHUNK_BYTES));
			if ($count === false || $count === 0) {
				if (self::quotaExceeded($folder->getFreeSpace(), $written + ($length - $offset))) {
					throw new NotEnoughSpaceException();
				}
				throw new RuntimeException('Failed to write new file bytes.');
			}
			$offset += $count;
			$written += $count;
		}
		return $written;
	}
}
