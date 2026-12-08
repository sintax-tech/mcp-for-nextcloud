<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use DOMElement;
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
	 * @param DOMElement|null $cell a c element, null when the cell does not exist
	 * @param array<int,string> $shared shared strings by index, at least those the cells point to
	 * @return array{kind:string,value:string} its kind (empty, text, number, boolean, error, date) and its stored text
	 */
	public static function read(?DOMElement $cell, array $shared): array {
		if ($cell === null) {
			return ['kind' => self::EMPTY, 'value' => ''];
		}
		$value = self::text($cell, 'v');
		$read = match ($cell->getAttribute('t')) {
			's' => ['kind' => XlsxCellValue::TEXT, 'value' => ($index = self::sharedIndex($cell)) === null ? '' : ($shared[$index] ?? '')],
			'inlineStr' => ['kind' => XlsxCellValue::TEXT, 'value' => XlsxXstring::decode(self::inline($cell))],
			'str' => ['kind' => XlsxCellValue::TEXT, 'value' => XlsxXstring::decode($value)],
			'b' => ['kind' => XlsxCellValue::BOOLEAN, 'value' => trim($value) === '1' ? 'TRUE' : 'FALSE'],
			'e' => ['kind' => 'error', 'value' => $value],
			'd' => ['kind' => 'date', 'value' => $value],
			default => ['kind' => XlsxCellValue::NUMBER, 'value' => trim($value)],
		};
		$empty = $read['value'] === '' && $cell->getAttribute('t') !== 'inlineStr' && $cell->getAttribute('t') !== 's';
		return $empty ? ['kind' => self::EMPTY, 'value' => ''] : $read;
	}

	/**
	 * @param string $xml the shared strings part
	 * @param list<int> $indexes the indexes wanted
	 * @return array<int,string> the text of each wanted index found, runs joined, phonetic hints left out, escapes decoded
	 * @throws \OCA\Mcp\Modules\Files\Office\OfficeRefusal when the part is unsafe
	 */
	public static function shared(string $xml, array $indexes): array {
		if ($indexes === []) {
			return [];
		}
		$wanted = array_flip($indexes);
		$last = max($indexes);
		return OfficeXml::stream($xml, static function (XMLReader $reader) use ($wanted, $last): array {
			$found = [];
			$index = -1;
			$skip = 0;
			while ($index <= $last && $reader->read()) {
				if ($reader->nodeType !== XMLReader::ELEMENT || $reader->namespaceURI !== XlsxWorkbook::MAIN) {
					continue;
				}
				if ($reader->localName === 'si' && $reader->depth === 1) {
					$index++;
					if (isset($wanted[$index])) {
						$found[$index] = $reader->isEmptyElement ? '' : XlsxXstring::decode(self::inline(self::expand($reader)));
					}
				}
			}
			return $found;
		});
	}

	/** @param DOMElement $cell a c element @return string its inline string, runs joined, phonetic hints left out */
	private static function inline(DOMElement $cell): string {
		$text = '';
		foreach ($cell->getElementsByTagNameNS(XlsxWorkbook::MAIN, 't') as $t) {
			if ($t->parentNode instanceof DOMElement && $t->parentNode->localName !== 'rPh') {
				$text .= $t->textContent;
			}
		}
		return $text;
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

	/** @param XMLReader $reader on an si element @return DOMElement that element, read whole */
	private static function expand(XMLReader $reader): DOMElement {
		$node = $reader->expand();
		if (!$node instanceof DOMElement) {
			throw new \OCA\Mcp\Modules\Files\Office\OfficeRefusal(\OCA\Mcp\Modules\Files\Office\OfficeRefusal::MALFORMED, 'shared string');
		}
		return $node;
	}
}
