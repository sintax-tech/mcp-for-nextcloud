<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use DOMElement;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use XMLReader;

/**
 * What a cell stores, as the plan shows it before the edit and the receipt reads it back after: its kind and its text,
 * with the `_xHHHH_` escapes of the text decoded ({@see XlsxXstring}).
 * A shared string is looked up only for the indexes the edit needs, streaming the shared strings part.
 */
final class XlsxCellReading {
	/** Kind of a cell with no value. */
	public const EMPTY = 'empty';
	/** Most nodes (runs, their formatting, attributes, text, comments) one shared string the edit reads may hold. */
	public const MAX_SHARED_ELEMENTS = 10000;
	/** Largest shared strings part read for the cells of an edit; it weighs in {@see XlsxEditBudget} as well. */
	public const MAX_SHARED_PART_BYTES = 6 * 1024 * 1024;
	/** Most bytes of text one shared string the edit reads may hold: Excel keeps 32767 characters in a cell. */
	public const MAX_SHARED_BYTES = 32767 * 4;

	/** Static reading only. */
	private function __construct() {
	}

	/**
	 * @param DOMElement|null $cell a c element, null when the cell does not exist
	 * @return int|null the shared string index it points to, null when it holds no shared string
	 */
	public static function sharedIndex(?DOMElement $cell): ?int {
		if ($cell === null || $cell->getAttribute('t') !== 's') {
			return null;
		}
		$value = trim(self::text($cell, 'v'));
		return ctype_digit($value) ? (int)$value : null;
	}

	/**
	 * @param string $xml a worksheet, within {@see XlsxSheetSize}
	 * @param list<XlsxCellRef> $refs the cells wanted
	 * @return list<int> the shared string indexes those cells point to, found by streaming
	 * @throws \OCA\Mcp\Modules\Files\Office\OfficeRefusal when the part is unsafe
	 */
	public static function sharedIndexes(string $xml, array $refs): array {
		$wanted = array_flip(array_map(static fn (XlsxCellRef $ref): string => $ref->a1(), $refs));
		return OfficeXml::stream($xml, static function (XMLReader $reader) use ($wanted): array {
			$indexes = [];
			while ($reader->read()) {
				if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'c' && $reader->namespaceURI === XlsxWorkbook::MAIN
					&& $reader->getAttribute('t') === 's' && isset($wanted[strtoupper((string)$reader->getAttribute('r'))])) {
					$cell = $reader->expand();
					$index = $cell instanceof DOMElement ? self::sharedIndex($cell) : null;
					if ($index !== null) {
						$indexes[$index] = $index;
					}
				}
			}
			return array_values($indexes);
		});
	}

	/**
	 * @param DOMElement|null $cell a c element, null when the cell does not exist
	 * @param array<int,array{kind:string,value:string,length:int,truncated:bool,digest:string}> $shared shared strings by index, at least those the cells point to
	 * @return array{kind:string,value:string,length:int,truncated:bool,digest:string} its kind (empty, text,
	 *         number, boolean, error, date) and its stored text, as {@see XlsxCellShown} shows it
	 * @throws OfficeRefusal when a shared string cell has no index, or one the shared strings do not hold
	 */
	public static function read(?DOMElement $cell, array $shared): array {
		if ($cell === null) {
			return XlsxCellShown::of(self::EMPTY, '');
		}
		$type = $cell->getAttribute('t');
		if ($type === 's') {
			// A shared string cell without an index, or with one the table does not hold, is refused as files_read does.
			return $shared[self::sharedIndex($cell) ?? -1] ?? throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'shared string');
		}
		$value = self::text($cell, 'v');
		[$kind, $text] = match ($type) {
			'inlineStr' => [XlsxCellValue::TEXT, self::inline($cell)],
			'str' => [XlsxCellValue::TEXT, XlsxXstring::decode($value)],
			'b' => [XlsxCellValue::BOOLEAN, trim($value) === '1' ? 'TRUE' : 'FALSE'],
			'e' => ['error', $value],
			'd' => ['date', $value],
			default => [XlsxCellValue::NUMBER, trim($value)],
		};
		return $text === '' && $type !== 'inlineStr' ? XlsxCellShown::of(self::EMPTY, '') : XlsxCellShown::of($kind, $text);
	}

	/**
	 * @param string $xml the shared strings part
	 * @param list<int> $indexes the indexes wanted
	 * @return array<int,array{kind:string,value:string,length:int,truncated:bool,digest:string}> each wanted index
	 *         found, runs joined, phonetic hints left out, escapes decoded, as {@see XlsxCellShown} keeps it
	 * @throws XlsxRefusal when a wanted string holds more than {@see self::MAX_SHARED_ELEMENTS} elements or
	 *                     {@see self::MAX_SHARED_BYTES} bytes of text
	 * @throws OfficeRefusal when the part is unsafe or its root is not a SpreadsheetML sst
	 */
	public static function shared(string $xml, array $indexes): array {
		if ($indexes === []) {
			return [];
		}
		$wanted = array_flip($indexes);
		$last = max($indexes);
		$found = OfficeXml::stream($xml, static function (XMLReader $reader) use ($wanted, $last): ?array {
			$found = [];
			$index = -1;
			$text = null;
			$elements = 0;
			$inText = false;
			$piece = '';
			$raw = 0;
			$skip = null;
			while ($reader->read()) {
				$type = $reader->nodeType;
				// Only SpreadsheetML counts: the root must be its sst, and an si, t, r or rPh of another namespace is no
				// string, no text and no hint, as the reader of files_read decides.
				$main = $reader->namespaceURI === XlsxWorkbook::MAIN;
				if ($type === XMLReader::ELEMENT && $reader->depth === 0 && (!$main || $reader->localName !== 'sst')) {
					throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'shared strings');
				}
				if ($type === XMLReader::ELEMENT && $reader->depth === 1 && $main && $reader->localName === 'si') {
					if (++$index > $last) {
						break;
					}
					$text = isset($wanted[$index]) ? '' : null;
					$elements = 0;
					if ($text !== null && $reader->isEmptyElement) {
						$found[$index] = XlsxCellShown::of(XlsxCellValue::TEXT, '');
						$text = null;
					}
				} elseif ($text === null) {
					continue;
				} elseif ($type !== XMLReader::END_ELEMENT && ($elements += 1 + ($type === XMLReader::ELEMENT ? $reader->attributeCount : 0)) > self::MAX_SHARED_ELEMENTS) {
					return null;
				} elseif ($type === XMLReader::ELEMENT) {
					if ($skip === null && $main && $reader->localName === 'rPh' && !$reader->isEmptyElement) {
						$skip = $reader->depth;
					} elseif ($skip === null && $main && $reader->localName === 't') {
						$inText = !$reader->isEmptyElement;
						$piece = '';
					}
				} elseif ($type === XMLReader::END_ELEMENT) {
					if ($skip !== null && $reader->depth === $skip) {
						$skip = null;
					} elseif ($main && $reader->localName === 't') {
						// Each run decodes on its own: an escape split across runs stays literal, as Excel and LibreOffice show it;
						// the runs join as UTF-16 units, so a surrogate pair split across two runs is one character.
						if ($inText) {
							$text .= XlsxXstring::units($piece);
						}
						$inText = false;
					} elseif ($reader->depth === 1 && $main && $reader->localName === 'si') {
						// Only the shown value is kept: the whole text of the string is dropped right here.
						$found[$index] = XlsxCellShown::of(XlsxCellValue::TEXT, XlsxXstring::text($text));
						$text = null;
						$raw = 0;
					}
				} elseif ($inText && $skip === null && in_array($type, [XMLReader::TEXT, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::CDATA], true)) {
					$piece .= $reader->value;
					$raw += strlen($reader->value);
					if ($raw > self::MAX_SHARED_BYTES) {
						return null;
					}
				}
			}
			return $found;
		});
		if ($found === null) {
			throw new XlsxRefusal(XlsxRefusal::PART_TOO_LARGE);
		}
		return $found;
	}

	/** @param DOMElement $cell a c element @return string its inline string, each run decoded then joined, phonetic hints left out */
	private static function inline(DOMElement $cell): string {
		$text = '';
		foreach ($cell->getElementsByTagNameNS(XlsxWorkbook::MAIN, 't') as $t) {
			if ($t->parentNode instanceof DOMElement && !($t->parentNode->localName === 'rPh' && $t->parentNode->namespaceURI === XlsxWorkbook::MAIN)) {
				// Each run decodes on its own, as in the shared strings, and runs join as UTF-16 units.
				$text .= XlsxXstring::units($t->textContent);
			}
		}
		return XlsxXstring::text($text);
	}

	/**
	 * @param DOMElement $cell a c element
	 * @param string $name a direct child name
	 * @return string the text of that child, '' when absent
	 */
	private static function text(DOMElement $cell, string $name): string {
		foreach ($cell->childNodes as $child) {
			if ($child instanceof DOMElement && $child->localName === $name) {
				return $child->textContent;
			}
		}
		return '';
	}
}
