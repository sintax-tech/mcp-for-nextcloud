<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\Results\DocumentDisplay;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Extraction\TextReadResult;
use OCA\Mcp\Platform\Text\VisibleText;

/** Keeps file text isolated from metadata and reports truncation outside the text. */
final class FileTextResult {
	/**
	 * @param string $text full file text, unchanged
	 * @param array<string, mixed> $metadata source path, revision, access and extraction information
	 * @return array{content:list<array{type:string, text:string}>, structuredContent:array<string,mixed>} one pure text block and metadata
	 */
	public function render(string $text, array $metadata): array {
		$data = DocumentDisplay::mark(TextReadResult::limit(['text' => $text] + $metadata, TextExtractor::MAX_CHARS))
			+ VisibleText::displayPath($metadata['path']);
		return ToolResult::structured($data['text'], $data);
	}
}
