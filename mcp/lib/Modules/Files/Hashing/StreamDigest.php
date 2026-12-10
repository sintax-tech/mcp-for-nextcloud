<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Hashing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\HashingMessages;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCP\Files\File;

/**
 * Calculates digests from the content of a file, read once in chunks through the native node stream
 * ({@see File::fopen()} in read mode), never through a path on disk and never whole in memory.
 *
 * The read stops and refuses as soon as it passes the size limit, and the result is refused when the bytes read differ
 * from the size the file had when the read began: no digest of a partial or changing content is ever returned.
 */
final class StreamDigest {
	/** Bytes read from the stream per step. */
	private const CHUNK = 1048576;

	/** Static calculation only. */
	private function __construct() {
	}

	/**
	 * @param File $file the admitted file
	 * @param int $size the size the file had when the call admitted it
	 * @param list<string> $algorithms algorithms asked, each one PHP's hash extension names alike
	 * @param int $limit largest number of bytes read
	 * @return array<string,string> lowercase hex digest per algorithm
	 * @throws ToolFailure when the file is over the limit, cannot be opened or read, or changed while read
	 */
	public static function compute(File $file, int $size, array $algorithms, int $limit): array {
		$stream = $file->fopen('r');
		if (!is_resource($stream)) {
			throw new ToolFailure(ReadingMessages::openFailed());
		}
		try {
			$contexts = array_combine($algorithms, array_map(static fn (string $algorithm) => hash_init($algorithm), $algorithms));
			$read = 0;
			while (!feof($stream)) {
				$chunk = fread($stream, self::CHUNK);
				if ($chunk === false) {
					throw new ToolFailure(ReadingMessages::readFailed());
				}
				if ($chunk === '') {
					break; // a stream that stops giving bytes ends the read; the size check below decides
				}
				$read += strlen($chunk);
				if ($read > $limit) {
					throw new ToolFailure(HashingMessages::tooLarge($limit));
				}
				foreach ($contexts as $context) {
					hash_update($context, $chunk);
				}
			}
		} finally {
			fclose($stream);
		}
		if ($read !== $size) {
			throw new ToolFailure(HashingMessages::changedDuringRead());
		}
		return array_map(static fn ($context): string => hash_final($context), $contexts);
	}
}
