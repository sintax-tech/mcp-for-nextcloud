<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Office\Docx;
use XMLReader;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
/** Streaming admission before libxml allocates a Word DOM; ceilings bound both native nodes and PHP spans. */
final class DocxPreflight {
	public const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
	public const MAX_BYTES = 3 * 1024 * 1024;
	public const MAX_TEXTS = 60000;
	public const MAX_PARAGRAPHS = 60000;
	public const MAX_ELEMENTS = 300000;
	/** Static admission only. */
	private function __construct() {}
	/** @param string $xml Word story or settings @return void */
	public static function inspect(string $xml): void {
		if (strlen($xml) > self::MAX_BYTES) { self::tooLarge(); }
		OfficeXml::stream($xml, static function (XMLReader $r): void {
			$texts = $paragraphs = $elements = 0;
			while ($r->read()) {
				if ($r->nodeType !== XMLReader::ELEMENT) { continue; }
				$elements += 1 + $r->attributeCount;
				if ($elements > self::MAX_ELEMENTS || $r->depth > 64) { self::tooLarge(); }
				if ($r->namespaceURI !== self::WORD) { continue; }
				$name = $r->localName;
				if (in_array($name, ['moveFrom', 'moveTo', 'ins', 'del', 'rPrChange', 'pPrChange', 'sectPrChange', 'tblPrChange', 'trPrChange', 'tcPrChange', 'numberingChange'], true)
					|| ($name === 'trackRevisions' && !in_array(strtolower((string)$r->getAttributeNs('val', self::WORD)), ['0', 'false', 'off'], true))) {
					throw new ToolFailure(Translator::t('Signed DOCX files and documents with tracked changes cannot be edited.'));
				}
				if (($name === 't' && ++$texts > self::MAX_TEXTS) || ($name === 'p' && ++$paragraphs > self::MAX_PARAGRAPHS)) { self::tooLarge(); }
			}
		});
	}
	/** @param string $xml serialized story @param string $expected exact text and structural separators before serialization @return void */
	public static function verifyText(string $xml, string $expected): void {
		$actual = OfficeXml::stream($xml, static function (XMLReader $r): string {
			$text = ''; $inside = false;
			while ($r->read()) {
				$word = $r->namespaceURI === self::WORD;
				if ($word && $r->localName === 't') {
					if ($r->nodeType === XMLReader::ELEMENT) { $inside = !$r->isEmptyElement; }
					elseif ($r->nodeType === XMLReader::END_ELEMENT) { $inside = false; }
				}
				if ($inside && in_array($r->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::WHITESPACE], true)) { $text .= $r->value; }
				if ($word && (($r->nodeType === XMLReader::ELEMENT && in_array($r->localName, ['br', 'cr', 'tab'], true))
					|| (in_array($r->localName, ['p', 'tc'], true) && ($r->nodeType === XMLReader::END_ELEMENT || ($r->nodeType === XMLReader::ELEMENT && $r->isEmptyElement))))) { $text .= "\n"; }
			}
			return $text;
		});
		if ($actual !== $expected) { throw new ToolFailure(Translator::t('The edited DOCX text could not be verified. Nothing was written.')); }
	}

	/** @return never */
	private static function tooLarge(): never {
		throw new ToolFailure(Translator::t('This document is too large to edit on the server. Use the Nextcloud editor instead.'));
	}
}
