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
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;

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

	/**
	 * @param string $text full admitted UTF-8 file text
	 * @param array<string,mixed> $metadata file source and extraction metadata
	 * @param int $offset zero-based Unicode character offset
	 * @param int $limit maximum Unicode characters in this response
	 * @return array{content:list<array{type:string,text:string}>, structuredContent:array<string,mixed>} bounded text and continuation metadata
	 */
	public function renderPage(string $text, array $metadata, int $offset, int $limit): array {
		$total = mb_strlen($text, 'UTF-8');
		if ($offset < 0 || $offset > $total || $limit < 1 || $limit > TextExtractor::MAX_CHARS) {
			throw new ToolFailure(ReadingMessages::invalidPageRange());
		}
		$body = mb_substr($text, $offset, $limit, 'UTF-8');
		$count = mb_strlen($body, 'UTF-8');
		$end = $offset + $count;
		$partial = $offset > 0 || $end < $total;
		$prefix = self::pagePrefix($text, $offset);
		$data = DocumentDisplay::mark([
			'text' => $prefix . $body,
			'offset' => $offset,
			'returned_characters' => $count,
			'total_characters' => $total,
			'truncated' => $partial,
			'has_more' => $end < $total,
			'next_offset' => $end < $total ? $end : null,
		] + ($partial ? ['truncation_notice' => ReadingMessages::textTruncated()] : []) + $metadata)
			+ VisibleText::displayPath($metadata['path']);
		if ($prefix !== '' && str_starts_with($data['text'], $prefix)) {
			$data['text'] = substr($data['text'], strlen($prefix));
		}
		$data['returned_characters'] = mb_strlen($data['text'], 'UTF-8');
		return ToolResult::structured($data['text'], $data);
	}

	/**
	 * @param string $text complete UTF-8 source
	 * @param int $offset zero-based source character offset
	 * @return string display context that does not appear in the page result
	 */
	private static function pagePrefix(string $text, int $offset): string {
		if ($offset === 0) {
			return '';
		}
		// Keep the source base for a leading selector. A space is safe context for
		// any other preceding character and prevents the initial-BOM exemption.
		$previous = mb_substr($text, $offset - 1, 1, 'UTF-8');
		return VisibleText::isVariationBase($previous) ? $previous : ' ';
	}
}
