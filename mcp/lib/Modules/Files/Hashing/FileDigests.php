<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Hashing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\HashingMessages;
use OCP\Files\File;

/**
 * The digests files_hash answers for one admitted file, always computed from one read of its content
 * ({@see StreamDigest}).
 *
 * The checksum Nextcloud keeps in its file cache is never used: it is the value a sync client sent with the upload,
 * Nextcloud does not verify it, and it can be stale, while files_hash promises an identifier calculated from the bytes.
 * A file above {@see self::MAX_BYTES} is refused before it is opened, whatever algorithms are asked. Nothing is
 * written, marked or versioned.
 */
final class FileDigests {
	/** @var list<string> algorithms files_hash offers, in answer order */
	public const ALGORITHMS = ['md5', 'sha256'];

	/** Largest file, in bytes, whose content is read to calculate a hash: 512 MiB. */
	public const MAX_BYTES = 536870912;

	/** Source of every digest: calculated from the content by this call. */
	public const SOURCE_COMPUTED = 'computed';

	/** Static composition only. */
	private function __construct() {
	}

	/**
	 * @param File $file the admitted file
	 * @param list<string> $algorithms algorithms asked, each one of {@see self::ALGORITHMS}
	 * @param int $limit largest size whose content is read; {@see self::MAX_BYTES} outside tests
	 * @return array<string,array{value:string,source:string}> digest and source per algorithm, in {@see self::ALGORITHMS} order
	 * @throws ToolFailure when the file is over the limit, unreadable or changed while read
	 */
	public static function of(File $file, array $algorithms, int $limit = self::MAX_BYTES): array {
		$algorithms = array_values(array_intersect(self::ALGORITHMS, $algorithms));
		$size = (int)$file->getSize();
		if ($size > $limit) {
			throw new ToolFailure(HashingMessages::tooLarge($limit));
		}
		$digests = StreamDigest::compute($file, $size, $algorithms, $limit);
		return array_map(static fn (string $value): array => ['value' => $value, 'source' => self::SOURCE_COMPUTED], $digests);
	}
}
