<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Extraction;

use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;

/** Cuts readable text on UTF-8 boundaries while keeping status outside its body. */
final class TextReadResult {
	/**
	 * @param array<string,mixed> $data full text in text plus source metadata
	 * @param int $maxChars maximum number of returned Unicode characters
	 * @return array<string,mixed> pure text, source metadata and explicit truncation status
	 */
	public static function limit(array $data, int $maxChars): array {
		$text = $data['text'];
		$total = mb_strlen($text, 'UTF-8');
		$truncated = $total > $maxChars;
		$body = $truncated ? mb_substr($text, 0, $maxChars, 'UTF-8') : $text;
		return array_replace($data, [
			'text' => $body,
			'truncated' => $truncated,
			'returned_characters' => mb_strlen($body, 'UTF-8'),
			'total_characters' => $total,
		] + ($truncated ? ['truncation_notice' => ReadingMessages::textTruncated()] : []));
	}
}
