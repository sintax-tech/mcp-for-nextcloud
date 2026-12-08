<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Extraction;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\Text\PdfSupplementaryCharacters;
use OCA\Mcp\Platform\Text\PdfTextParser;
use OCA\Mcp\Platform\Text\XmlCharset;
use OCA\Mcp\Modules\Files\Office\OfficeDocumentText;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use OCA\Mcp\Modules\Files\Office\RelationshipsPart;
use OCP\Files\File;
use OCP\ITempManager;
use Smalot\PdfParser\Config;

/** Reads a file within a byte limit and turns text, PDF, DOCX, ODT, ODS, XLSX and PPTX into plain text. */
class TextExtractor {
	/** Default file-read ceiling when the administrator set none, in bytes. Not the zip-entry cap. */
	public const MAX_BYTES = FileReadLimit::DEFAULT_MAX_BYTES;
	/** Characters returned by files_read and resources/read before the text is truncated. */
	public const MAX_CHARS = \OCA\Mcp\Mcp\Resources\FileTextResource::MAX_CHARS;
	/** Extensions returned as UTF-8 text. */
	private const TEXT_EXTENSIONS = ['txt', 'md', 'markdown', 'csv', 'tsv', 'json', 'xml', 'yaml', 'yml', 'log', 'ini', 'conf', 'html', 'htm', 'css', 'js', 'ts', 'php', 'py', 'sh', 'sql', 'svg', 'ics', 'vcf', 'rtf', 'tex'];
	/** Non text/* MIME types that are still text. */
	private const TEXT_MIMES = ['application/json', 'application/xml', 'application/x-yaml', 'application/yaml', 'application/javascript', 'application/x-php', 'application/sql', 'image/svg+xml'];
	/** MIME type of Word documents. */
	private const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
	/** Macro-enabled Word document: read as text like a DOCX. */
	public const DOCM = 'application/vnd.ms-word.document.macroEnabled.12';
	/** MIME type of OpenDocument text. */
	private const ODT = 'application/vnd.oasis.opendocument.text';
	/** MIME type of OpenDocument spreadsheets (#72). */
	public const ODS = 'application/vnd.oasis.opendocument.spreadsheet';

	/** XLSX and PPTX, through a safe package. */
	private OfficeDocumentText $office;

	/**
	 * @param ITempManager $tempManager the server's temporary files
	 * @param FileReadLimit $readLimit the administrator's read ceiling
	 * @param OfficeDocumentText|null $office XLSX and PPTX text; built on the same temporary files when not given
	 */
	public function __construct(
		private ITempManager $tempManager,
		private FileReadLimit $readLimit,
		?OfficeDocumentText $office = null,
	) {
		$this->office = $office ?? new OfficeDocumentText(new OfficePackages($tempManager));
	}

	/**
	 * @return int effective file-read ceiling in bytes
	 */
	public function maxFileBytes(): int {
		return $this->readLimit->maxBytes();
	}

	/**
	 * @param File $file file whose MIME type and extension are checked
	 * @return bool whether the file is plain text (and therefore readable as-is and editable)
	 */
	public static function isText(File $file): bool {
		return self::isTextNamed($file->getName(), (string)$file->getMimetype());
	}

	/**
	 * @param string $name file name, whose extension counts as text
	 * @param string $mime MIME type of the file
	 * @return bool whether these two describe plain text, for a node or for a stored version alike
	 */
	public static function isTextNamed(string $name, string $mime): bool {
		$mime = strtolower($mime);
		return str_starts_with($mime, 'text/') || in_array($mime, self::TEXT_MIMES, true)
			|| in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::TEXT_EXTENSIONS, true);
	}

	/**
	 * @param string $name file name
	 * @param string $mime MIME type of the file
	 * @return bool whether the file can be extracted into text (plain text, PDF, DOCX, ODT, ODS, XLSX, PPTX)
	 */
	public static function canExtract(string $name, string $mime): bool {
		$mime = strtolower($mime);
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		return $mime === 'application/pdf' || $extension === 'pdf'
			|| self::isWordDocument($name, $mime)
			|| $mime === self::ODT || $extension === 'odt'
			|| $mime === self::ODS || $extension === 'ods'
			|| OfficeDocumentText::kind($name, $mime) !== null
			|| self::isTextNamed($name, $mime);
	}

	/**
	 * @param string $name file name
	 * @param string $mime MIME type of the file
	 * @return bool whether it is a Word document read as text: DOCX, or macro-enabled DOCM whose macros are never read
	 */
	public static function isWordDocument(string $name, string $mime): bool {
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		return in_array(strtolower($mime), [self::DOCX, strtolower(self::DOCM)], true) || in_array($extension, ['docx', 'docm'], true);
	}

	/**
	 * @param string $name file name
	 * @param string $mime original file MIME type
	 * @return string MIME type of the extracted content (text/plain for converted documents, original for text/*)
	 */
	public static function textMime(string $name, string $mime): string {
		$lowerMime = strtolower($mime);
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		if ($lowerMime === 'application/pdf' || $extension === 'pdf'
			|| self::isWordDocument($name, $mime)
			|| $lowerMime === self::ODT || $extension === 'odt'
			|| $lowerMime === self::ODS || $extension === 'ods'
			|| OfficeDocumentText::kind($name, $mime) !== null) {
			return 'text/plain';
		}
		return $mime !== '' ? $mime : 'text/plain';
	}

	/**
	 * Same extraction for content that is not a node, so a stored version reads exactly like a file.
	 *
	 * @param string $bytes raw content within MAX_BYTES
	 * @param string $name file name the content came from, whose extension counts as text
	 * @param string $mime MIME type the content came from
	 * @param int|null $limit already selected read ceiling
	 * @param bool $throwOnFailure propagate parser errors so tool notices can stay outside the text
	 * @return string extracted text; a localized extraction-failure notice for a corrupt document unless errors propagate
	 * @throws ToolFailure for an unsupported format
	 * @throws \Throwable on parser failure when $throwOnFailure is true
	 */
	public function extractBytes(string $bytes, string $name, string $mime, ?int $limit = null, bool $throwOnFailure = false): string {
		$limit ??= $this->maxFileBytes();
		$mime = strtolower($mime);
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		if ($mime === 'application/pdf' || $extension === 'pdf') {
			return ExtractionAttempt::run($name, fn () => $this->pdf($bytes, $limit), $throwOnFailure);
		}
		if (self::isWordDocument($name, $mime)) {
			// A DOCX is an OPC package: markup compatibility in any of its relationship parts refuses it, as for XLSX and PPTX.
			return ExtractionAttempt::run($name, fn () => $this->zipXml($bytes, 'word/document.xml', ['#</w:p>#' => "\n", '#<w:tab\s*/>#' => "\t", '#<w:(br|cr)\b[^>]*/>#' => "\n"],
				RelationshipsPart::assertNoCompatibility(...)), $throwOnFailure);
		}
		if ($mime === self::ODT || $extension === 'odt') {
			return ExtractionAttempt::run($name, fn () => $this->zipXml($bytes, 'content.xml', ['#</text:(p|h)>#' => "\n", '#<text:tab\s*/>#' => "\t", '#<text:line-break\s*/>#' => "\n", '#<text:s\s*/>#' => ' ']), $throwOnFailure);
		}
		if (($kind = OfficeDocumentText::kind($name, $mime)) !== null) {
			return ExtractionAttempt::run($name, fn () => $this->office->read($bytes, $kind)['text'], $throwOnFailure);
		}
		if ($mime === self::ODS || $extension === 'ods') {
			return ExtractionAttempt::run($name, fn () => OdsText::extract($this->zipEntry($bytes, 'content.xml')), $throwOnFailure);
		}
		if (self::isTextNamed($name, $mime)) {
			return mb_scrub($bytes, 'UTF-8');
		}
		throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\ReadingMessages::unsupportedFormat());
	}

	/**
	 * @param string $bytes the whole XLSX or PPTX file
	 * @param string $kind 'xlsx' or 'pptx'
	 * @return array<string,mixed> the text, and for a workbook the A1 range of each sheet and the note on stored numbers
	 * @throws \Throwable the refusal of the package or of the cell ceiling
	 */
	public function office(string $bytes, string $kind): array {
		return $this->office->read($bytes, $kind);
	}

	/**
	 * Refuses before opening when the size is known, and never buffers more than the limit + 1 byte.
	 *
	 * @param File $file file to read
	 * @param int|null $limit ceiling already selected by a tool read
	 * @return string raw bytes
	 * @throws ToolFailure over the byte limit or when the stream cannot be read
	 */
	public function read(File $file, ?int $limit = null): string {
		return $this->readLimited($file, $limit ?? $this->maxFileBytes());
	}

	/**
	 * @param int $limit ceiling already chosen for this read, in bytes
	 */
	private function readLimited(File $file, int $limit): string {
		if ($file->getSize() > $limit) {
			throw new ToolFailure(self::tooLarge($limit));
		}
		$handle = $file->fopen('r');
		if ($handle === false) {
			throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\ReadingMessages::openFailed());
		}
		try {
			$bytes = stream_get_contents($handle, $limit + 1);
		} finally {
			fclose($handle);
		}
		if ($bytes === false) {
			throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\ReadingMessages::readFailed());
		}
		if (strlen($bytes) > $limit) {
			throw new ToolFailure(self::tooLarge($limit));
		}
		return $bytes;
	}

	/**
	 * @param int $limit ceiling the refusal names, in bytes; the default ceiling when omitted
	 * @return string client message for a file over $limit
	 */
	public static function tooLarge(int $limit = self::MAX_BYTES): string {
		return \OCA\Mcp\Modules\Files\Presentation\ReadingMessages::readTooLarge($limit);
	}

	/**
	 * Extracts the text of a PDF with smalot/pdfparser. Embedded images are not retained and the decode
	 * memory is capped per stream, so a hostile or huge file cannot exhaust PHP memory. {@see PdfTextParser} reads the names of objects
	 * stored in object streams, where ocrmypdf keeps the page that draws the Tesseract text layer.
	 *
	 * @param string $bytes raw PDF content, already within $limit
	 * @param int $limit file ceiling of this read; the decode allowance is four times that, once, per stream
	 * @return string plain text of all pages
	 * @throws \Exception when the PDF cannot be parsed
	 */
	private function pdf(string $bytes, int $limit): string {
		$config = new Config();
		$config->setRetainImageContent(false);
		$config->setDecodeMemoryLimit($limit * 4);
		$document = (new PdfTextParser([], $config))->parseContent($bytes);
		PdfSupplementaryCharacters::restore($document);
		return $document->getText();
	}

	/**
	 * @param string $entry XML entry holding the document body
	 * @param array<string, string> $breaks regex => replacement applied before stripping tags
	 * @param (callable(\ZipArchive):void)|null $inspect checks the whole archive before the entry is read
	 * @throws \RuntimeException when the archive or entry is missing, unreadable or too large
	 * @throws \OCA\Mcp\Modules\Files\Office\OfficeRefusal for a DTD or past the markup ceiling ({@see OfficeXml::guard()})
	 */
	private function zipXml(string $bytes, string $entry, array $breaks, ?callable $inspect = null): string {
		$xml = $this->zipEntry($bytes, $entry, $inspect);
		OfficeXml::guard($xml); // the same checks as every other document part: no DTD, no flood of markup
		$text = strip_tags((string)preg_replace(array_keys($breaks), array_values($breaks), $xml));
		return html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
	}

	/**
	 * One XML entry of an OpenDocument or Office archive, inflated within {@see FileReadLimit::ZIP_ENTRY_MAX_BYTES}.
	 *
	 * @param string $bytes the archive
	 * @param string $entry XML entry holding the document body
	 * @param (callable(\ZipArchive):void)|null $inspect checks the whole archive before the entry is read
	 * @return string the entry, in UTF-8
	 * @throws \RuntimeException when the archive or entry is missing, unreadable or too large
	 */
	private function zipEntry(string $bytes, string $entry, ?callable $inspect = null): string {
		$path = $this->tempManager->getTemporaryFile('.zip');
		if ($path === false) {
			throw new \RuntimeException('no temp file');
		}
		try {
			file_put_contents($path, $bytes);
			$zip = new \ZipArchive();
			if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
				throw new \RuntimeException('not a zip');
			}
			try {
				if ($inspect !== null) {
					$inspect($zip);
				}
				$stat = $zip->statName($entry);
				// The declared size guards against zip bombs; the read length caps a lying header.
				// This cap stays fixed when the administrator raises the file-read ceiling.
				$zipLimit = FileReadLimit::ZIP_ENTRY_MAX_BYTES;
				if ($stat === false || $stat['size'] > $zipLimit) {
					throw new \RuntimeException('entry missing or too large');
				}
				$xml = $zip->getFromName($entry, $zipLimit);
			} finally {
				$zip->close();
			}
		} finally {
			@unlink($path);
		}
		if (!is_string($xml)) {
			throw new \RuntimeException('unreadable entry');
		}
		return XmlCharset::toUtf8($xml);
	}
}
