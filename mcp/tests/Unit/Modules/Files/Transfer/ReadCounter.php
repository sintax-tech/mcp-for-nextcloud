<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Transfer;

/** Counts the bytes that leave a stream, still readable after whoever read it closed it. */
final class ReadCounter extends \php_user_filter {
	/** Bytes read so far. */
	public int $bytes = 0;

	/**
	 * @param resource $stream stream to count
	 * @return self the live count
	 */
	public static function on($stream): self {
		stream_filter_register('mcp.read-counter', self::class);
		$count = new self();
		stream_filter_append($stream, 'mcp.read-counter', STREAM_FILTER_READ, $count);
		return $count;
	}

	/** {@inheritDoc} */
	public function filter($in, $out, &$consumed, bool $closing): int {
		while (($bucket = stream_bucket_make_writeable($in)) !== null) {
			$consumed += $bucket->datalen;
			$this->params->bytes += $bucket->datalen;
			stream_bucket_append($out, $bucket);
		}
		return PSFS_PASS_ON;
	}
}
