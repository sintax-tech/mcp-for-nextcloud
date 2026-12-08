<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Extraction;

use OCP\Files\File;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;

/** Extracts tool text without adding notices or normalizing the bytes of UTF-8 text files. */
final class ToolTextContent {
	/** @param TextExtractor $extractor bounded native file reads and document parsers */
	public function __construct(private TextExtractor $extractor) {
	}

	/** @return int current byte ceiling used for text reads and byte-preserving snippet writes */
	public function maxFileBytes(): int {
		return $this->extractor->maxFileBytes();
	}

	/** @param File $file admitted file @return array{text:string, extraction_method:string, lossless:bool, lossless_reason?:string, notice?:string} full text and its origin */
	public function read(File $file): array {
		$limit = $this->extractor->maxFileBytes();
		return $this->fromBytes($this->extractor->read($file, $limit), $file->getName(), (string)$file->getMimetype(), $limit);
	}

	/**
	 * Raw bytes of a file, bounded by the same read ceiling as a text read: no new limit exists for binary delivery.
	 *
	 * @param File $file admitted file
	 * @return string the exact file bytes, at most maxFileBytes() long
	 * @throws \OCA\Mcp\Mcp\Tools\Results\ToolFailure when the file is over the read ceiling or cannot be read
	 */
	public function raw(File $file): string {
		return $this->extractor->read($file, $this->extractor->maxFileBytes());
	}

	/**
	 * @param string $bytes bounded source bytes
	 * @param string $name original file name
	 * @param string $mime original MIME type
	 * @param int|null $limit ceiling already selected for a version read
	 * @return array{text:string, extraction_method:string, lossless:bool, lossless_reason?:string, notice?:string} full text and extraction method
	 */
	public function fromBytes(string $bytes, string $name, string $mime, ?int $limit = null): array {
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		$method = match (true) {
			strtolower($mime) === 'application/pdf' || $extension === 'pdf' => 'pdf',
			strtolower($mime) === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' || $extension === 'docx' => 'docx',
			strtolower($mime) === 'application/vnd.oasis.opendocument.text' || $extension === 'odt' => 'odt',
			default => 'plain_text',
		};
		if ($method === 'plain_text' && TextExtractor::isTextNamed($name, $mime)) {
			if (!mb_check_encoding($bytes, 'UTF-8')) {
				return ['text' => mb_scrub($bytes, 'UTF-8'), 'extraction_method' => $method, 'lossless' => false, 'lossless_reason' => 'invalid_utf8'];
			}
			return ['text' => $bytes, 'extraction_method' => $method, 'lossless' => true];
		}
		try {
			$text = $this->extractor->extractBytes($bytes, $name, $mime, $limit, true);
		} catch (\Throwable $error) {
			if ($method === 'plain_text') {
				throw $error;
			}
			return ['text' => '', 'extraction_method' => $method, 'lossless' => false,
				'lossless_reason' => 'extraction_failed', 'notice' => ReadingMessages::notExtracted($name)];
		}
		return ['text' => $text, 'extraction_method' => $method, 'lossless' => false, 'lossless_reason' => 'document_extraction'];
	}
}
