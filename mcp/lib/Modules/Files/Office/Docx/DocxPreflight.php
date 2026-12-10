<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Docx;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficePackage;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use OCA\Mcp\Modules\Files\Office\OoxmlNamespaces;
use XMLReader;

/** Bounds native XML nodes, PHP run indexes and the bytes held during ZIP rewriting. */
final class DocxPreflight {
	public const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
	public const MAX_BYTES = 3 * 1024 * 1024;
	public const MAX_SCANNED_BYTES = 12 * 1024 * 1024;
	public const MAX_PACKAGE_BYTES = 32 * 1024 * 1024;
	// XML also occupies native parser buffers and projected text during the edit.
	public const MAX_COMBINED_BYTES = 36 * 1024 * 1024;
	public const MAX_STORED_BYTES = 12 * 1024 * 1024;
	public const MAX_UNITS = 240000;
	private const MAX_PARAGRAPHS = 60000;
	private const MAX_DEPTH = 64;

	private function __construct() {}

	/**
	 * @param string $xml Word story, settings or package metadata
	 * @param bool $revisions whether Word revision markers must refuse the edit
	 * @param (callable(XMLReader):void)|null $consume projection updated only after each event passes admission
	 * @param int $unitLimit remaining package allocation budget
	 * @return int estimated allocation units, including native nodes and PHP span or boundary records
	 */
	public static function inspect(string $xml, bool $revisions = true, ?callable $consume = null, int $unitLimit = self::MAX_UNITS): int {
		if (strlen($xml) > self::MAX_BYTES) {
			self::tooLarge();
		}
		return OfficeXml::stream($xml, static function (XMLReader $reader) use ($revisions, $consume, $unitLimit): int {
			$units = $paragraphs = 0;
			while ($reader->read()) {
				$isElement = $reader->nodeType === XMLReader::ELEMENT;
				$word = $isElement && $reader->namespaceURI === self::WORD;
				$strictWord = $isElement && !$word && OoxmlNamespaces::isStrict($reader->namespaceURI, OoxmlNamespaces::WORD);
				if ($strictWord && $consume !== null) {
					throw new ToolFailure(Translator::t('ISO Strict DOCX files cannot be edited on the server. Use the Nextcloud editor instead.'));
				}
				$name = $reader->localName;
				// End tags have no allocation of their own. Every other event, including whitespace and PIs, does.
				$units += match (true) {
					$isElement => 1 + 2 * $reader->attributeCount + ($word && $name === 't' ? 4 : 2),
					$reader->nodeType === XMLReader::END_ELEMENT => 0,
					default => 2,
				};
				if ($units > $unitLimit || $reader->depth > self::MAX_DEPTH
					|| ($word && $name === 'p' && ++$paragraphs > self::MAX_PARAGRAPHS)) {
					self::tooLarge();
				}
				if ($revisions && ($word || $strictWord)
					&& (in_array($name, OfficePackage::REVISIONS, true)
						|| ($name === 'trackRevisions' && !in_array(strtolower((string)$reader->getAttributeNs('val', $reader->namespaceURI)), ['0', 'false', 'off'], true)))) {
					throw new ToolFailure(Translator::t('Signed DOCX files and documents with tracked changes cannot be edited.'));
				}
				if ($consume !== null) {
					$consume($reader);
				}
			}
			return $units;
		});
	}

	/** @param int $units combined estimated allocations across Word parts @param int $bytes combined expanded archive bytes @param int $scannedBytes combined XML bytes parsed @return void */
	public static function assertCombined(int $units, int $bytes, int $scannedBytes): void {
		if ($units > self::MAX_UNITS || $bytes > self::MAX_PACKAGE_BYTES || $scannedBytes > self::MAX_SCANNED_BYTES
			|| $bytes + $scannedBytes > self::MAX_COMBINED_BYTES) {
			self::tooLarge();
		}
	}

	/** @return never */
	public static function tooLarge(): never {
		throw new ToolFailure(Translator::t('This document is too large to edit on the server. Use the Nextcloud editor instead.'));
	}
}
