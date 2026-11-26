<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Extraction;

use OCA\Mcp\Mcp\Resources\FileTextResource;
use OCP\Files\File;

/** Exposes pure file text and resource item metadata through the file resource port. */
final class ExtractedFileText implements FileTextResource {
	/** @param ToolTextContent $content byte-preserving file text extraction */
	public function __construct(private ToolTextContent $content) {
	}
	/** @param string $name filename @param string $mime declared MIME type @return bool whether extraction is supported */
	public function canExtract(string $name, string $mime): bool { return TextExtractor::canExtract($name, $mime); }
	/** @param string $name filename @param string $mime declared MIME type @return string extracted text MIME type */
	public function textMime(string $name, string $mime): string { return TextExtractor::textMime($name, $mime); }
	/** @param File $file visible file @param int $maxChars character budget @return string pure file text */
	public function readText(File $file, int $maxChars = self::MAX_CHARS): string {
		return $this->readContent($file, $maxChars)['text'];
	}
	/**
	 * @param File $file admitted native file
	 * @param int $maxChars maximum number of extracted characters
	 * @return array{text:string, _meta:array<string,mixed>} resource body and status metadata
	 */
	public function readContent(File $file, int $maxChars = self::MAX_CHARS): array {
		$data = TextReadResult::limit($this->content->read($file), $maxChars);
		return ['text' => $data['text'], '_meta' => array_diff_key($data, ['text' => true])];
	}
}
