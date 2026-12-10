<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use OCA\Mcp\Modules\Files\Extraction\OdsText;
use XMLReader;

/**
 * The shared-string table of an XLSX workbook, streamed. It is held in memory while the sheets are read, so every
 * fragment counts against {@see OdsText::MAX_BYTES} before it is kept, apart from the text written out of it.
 * Packed offsets keep the index affordable even when the table contains many short strings.
 */
final class XlsxSharedStrings {
	/** Decoded strings, back to back. */
	private string $text = '';
	/** Four bytes per offset, including the start of the first string. */
	private string $offsets = "\0\0\0\0";
	/** Number of strings kept. */
	private int $count = 0;

	/** Only the reader assembles a string table. */
	private function __construct() {}

	/** @param int $index zero-based string index @return string|null decoded text, or null for a missing index */
	public function at(int $index): ?string {
		if ($index < 0 || $index >= $this->count) {
			return null;
		}
		$range = unpack('Vstart/Vend', $this->offsets, $index * 4);
		return substr($this->text, $range['start'], $range['end'] - $range['start']);
	}

	/** @param string $text one decoded string @return void */
	private function append(string $text): void {
		$this->text .= $text;
		$this->offsets .= pack('V', strlen($this->text));
		$this->count++;
	}

	/**
	 * @param string $xml the sharedStrings part
	 * @return self|null the string table with runs joined, phonetic hints left out and `_xHHHH_` escapes decoded;
	 *                           null when the table passes {@see OdsText::MAX_BYTES} or holds more than {@see OdsText::MAX_CELLS} items; nothing more is kept
	 * @throws OfficeRefusal when the part is malformed or declares a DTD
	 */
	public static function read(string $xml): ?self {
		return OfficeXml::stream($xml, static function (XMLReader $reader): ?self {
			$bytes = 0;
			$strings = new self();
			$current = null;
			$inText = false;
			$skipDepth = null;
			while ($reader->read()) {
				if ($skipDepth !== null) {
					if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $skipDepth) {
						$skipDepth = null;
					}
					continue;
				}
				if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 0) {
					OoxmlNamespaces::assertRoot($reader, OoxmlNamespaces::SPREADSHEET);
				}
				if ($reader->nodeType === XMLReader::ELEMENT && OoxmlNamespaces::is((string)$reader->namespaceURI, OoxmlNamespaces::SPREADSHEET)) {
					if ($reader->localName === 'si') {
						if ($strings->count >= OdsText::MAX_CELLS) { // more strings than cells could ever show
							return null;
						}
						$current = '';
						if ($reader->isEmptyElement) {
							$strings->append('');
							$current = null;
						}
					} elseif ($reader->localName === 'rPh' && !$reader->isEmptyElement) {
						$skipDepth = $reader->depth;
					} elseif ($reader->localName === 't') {
						$inText = !$reader->isEmptyElement;
					}
				} elseif ($inText && $current !== null && in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::CDATA], true)) {
					// The table is kept in memory: its own fragments count against the byte ceiling before they are kept.
					$bytes += strlen($reader->value);
					if ($bytes > OdsText::MAX_BYTES) {
						return null;
					}
					$current .= $reader->value;
				} elseif ($reader->nodeType === XMLReader::END_ELEMENT && OoxmlNamespaces::is((string)$reader->namespaceURI, OoxmlNamespaces::SPREADSHEET)) {
					if ($reader->localName === 't') {
						$inText = false;
					} elseif ($reader->localName === 'si' && $current !== null) {
						$strings->append(XlsxEscapes::decode($current));
						$current = null;
					}
				}
			}
			return $strings;
		});
	}
}
