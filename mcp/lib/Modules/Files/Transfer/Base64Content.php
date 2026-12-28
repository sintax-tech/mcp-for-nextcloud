<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Transfer;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\TransferMessages;

/**
 * Strict base64 of RFC 4648 section 4: the standard alphabet, padding required, no space, line break or data: prefix,
 * and zero trailing bits. The decoded size is known from the length of the text, so content over the limit is refused
 * before it is decoded. No refusal repeats any part of the content.
 */
final class Base64Content {
	/** Standard alphabet, without the padding. */
	private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

	/** Static decoding only. */
	private function __construct() {
	}

	/**
	 * @param string $encoded the text the client sent
	 * @param int $limit largest decoded size, in bytes
	 * @return string the decoded bytes, never empty
	 * @throws ToolFailure when the content is over the limit, empty or not strict base64
	 */
	public static function decode(#[\SensitiveParameter] string $encoded, int $limit): string {
		$length = strlen($encoded);
		$padding = match (true) {
			str_ends_with($encoded, '==') => 2,
			str_ends_with($encoded, '=') => 1,
			default => 0,
		};
		if (intdiv($length, 4) * 3 - $padding > $limit) {
			throw new ToolFailure(TransferMessages::tooLargeToReceive($limit));
		}
		// base64_decode() skips white space even when strict, so the alphabet is checked here.
		if ($length === 0 || $length % 4 !== 0 || strspn($encoded, self::ALPHABET) !== $length - $padding) {
			throw new ToolFailure(TransferMessages::invalidBase64());
		}
		$bytes = base64_decode($encoded, true);
		// Only the last group can hide bits that decoding drops.
		if ($bytes === false || base64_encode(substr($bytes, -(3 - $padding))) !== substr($encoded, -4)) {
			throw new ToolFailure(TransferMessages::invalidBase64());
		}
		return $bytes;
	}
}
