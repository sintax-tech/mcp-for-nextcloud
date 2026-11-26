<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;

/** Keeps file text isolated from metadata and reports truncation outside the text. */
final class FileTextResult {
	/**
	 * @param string $text full file text, unchanged
	 * @param array<string, mixed> $metadata source path, revision, access and extraction information
	 * @return array{content:list<array{type:string, text:string}>, structuredContent:array<string,mixed>} one pure text block and metadata
	 */
	public function render(string $text, array $metadata): array {
		$total = mb_strlen($text, 'UTF-8');
		$truncated = $total > TextExtractor::MAX_CHARS;
		$body = $truncated ? mb_substr($text, 0, TextExtractor::MAX_CHARS, 'UTF-8') : $text;
		return ToolResult::structured($body, array_replace($metadata, [
			'truncated' => $truncated,
			'returned_characters' => mb_strlen($body, 'UTF-8'),
			'total_characters' => $total,
		]));
	}
}
