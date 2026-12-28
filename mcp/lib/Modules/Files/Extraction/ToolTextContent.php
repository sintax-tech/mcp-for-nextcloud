<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Extraction;

use OCA\Mcp\Platform\FileAccess\DownloadPermission;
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

	/**
	 * @param File $file admitted file
	 * @return string its stored bytes, within the read ceiling
	 */
	public function bytes(File $file): string {
		return $this->extractor->read($file, $this->extractor->maxFileBytes());
	}

	/**
	 * @param File $file admitted file
	 * @param string $bytes its bytes, already read
	 * @return string the readable text of them, as {@see self::read()} gives it
	 */
	public function textOf(File $file, string $bytes): string {
		return $this->fromBytes($bytes, $file->getName(), (string)$file->getMimetype(), $this->extractor->maxFileBytes())['text'];
	}

	/** @param File $file admitted file @return array{text:string, extraction_method:string, lossless:bool, lossless_reason?:string, notice?:string} full text and its origin */
	public function read(File $file): array {
		DownloadPermission::assertAllowed($file);
		$limit = $this->extractor->maxFileBytes();
		$bytes = $this->extractor->read($file, $limit);
		DownloadPermission::assertAllowed($file);
		return $this->fromBytes($bytes, $file->getName(), (string)$file->getMimetype(), $limit);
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
			TextExtractor::isWordDocument($name, $mime) => 'docx',
			strtolower($mime) === 'application/vnd.oasis.opendocument.text' || $extension === 'odt' => 'odt',
			strtolower($mime) === TextExtractor::ODS || $extension === 'ods' => 'ods',
			\OCA\Mcp\Modules\Files\Office\OfficeDocumentText::kind($name, $mime) !== null => (string)\OCA\Mcp\Modules\Files\Office\OfficeDocumentText::kind($name, $mime),
			default => 'plain_text',
		};
		if ($method === 'plain_text' && TextExtractor::isTextNamed($name, $mime)) {
			if (!mb_check_encoding($bytes, 'UTF-8')) {
				return ['text' => mb_scrub($bytes, 'UTF-8'), 'extraction_method' => $method, 'lossless' => false, 'lossless_reason' => 'invalid_utf8'];
			}
			return ['text' => $bytes, 'extraction_method' => $method, 'lossless' => true];
		}
		try {
			if ($method === 'xlsx' || $method === 'pptx') {
				$office = $this->extractor->office($bytes, $method);
				return ['text' => trim(\OCA\Mcp\Platform\Text\ExtractedText::utf8($office['text'], preserveControls: true), " \t\n"), 'extraction_method' => $method,
					'lossless' => false, 'lossless_reason' => 'document_extraction'] + array_diff_key($office, ['text' => true]);
			}
			$text = $this->extractor->extractBytes($bytes, $name, $mime, $limit, true);
		} catch (\Throwable $error) {
			if ($method === 'plain_text') {
				throw $error;
			}
			if (($refusal = OfficeRefusals::reason($error)) !== null) {
				return ['text' => '', 'extraction_method' => $method, 'lossless' => false,
					'lossless_reason' => $refusal, 'notice' => (string)OfficeRefusals::notice($error)];
			}
			if ($error instanceof SpreadsheetTooLarge) {
				return ['text' => '', 'extraction_method' => $method, 'lossless' => false,
					'lossless_reason' => 'spreadsheet_too_large', 'notice' => $error->getMessage()];
			}
			return ['text' => '', 'extraction_method' => $method, 'lossless' => false,
				'lossless_reason' => 'extraction_failed', 'notice' => ReadingMessages::notExtracted($name)];
		}
		return ['text' => $text, 'extraction_method' => $method, 'lossless' => false, 'lossless_reason' => 'document_extraction'];
	}
}
