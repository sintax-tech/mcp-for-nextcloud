<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;

/**
 * Decodes the strict-base64 payload of files_upload_base64 and checks its decoded size against the upload limit
 * before anything is written: an invalid encoding is a parameter error, an oversized payload a refusal, and the
 * encoded length is checked first so an oversized payload is refused without decoding it.
 */
final class Base64Payload {
	/** Static helpers only. */
	private function __construct() {
	}

	/**
	 * @param string $contentBase64 the validated string argument, never logged
	 * @param int $limit decoded-size limit in bytes
	 * @return array{0: string, 1: int} the decoded bytes and their size
	 * @throws ArgumentValidationException when the string is not strict base64
	 * @throws ToolFailure when the decoded size exceeds the limit
	 */
	public static function decode(#[\SensitiveParameter] string $contentBase64, int $limit): array {
		if (strlen($contentBase64) > intdiv($limit * 4, 3) + 4) {
			throw new ToolFailure(CreationMessages::base64TooLarge($limit));
		}
		$bytes = base64_decode($contentBase64, true);
		if ($bytes === false || base64_encode($bytes) !== $contentBase64) {
			throw new ArgumentValidationException('Invalid argument: content_base64', 'content_base64', CreationMessages::base64Invalid());
		}
		$size = strlen($bytes);
		if ($size > $limit) {
			throw new ToolFailure(CreationMessages::base64TooLarge($limit));
		}
		return [$bytes, $size];
	}
}
