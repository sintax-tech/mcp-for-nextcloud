<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Extraction;

use XMLReader;

/**
 * The text of an OpenDocument spreadsheet (#72), from its content.xml, streamed with XMLReader.
 *
 * One section `## <sheet name>` per sheet, one line per row, cells separated by a tab. A cell shows the text Calc
 * displays (its text:p paragraphs, so numbers and dates read as formatted); paragraphs and line breaks inside a cell
 * become " / " and a tab inside a cell becomes a space, so a cell never breaks its row. A covered (merged) cell is an
 * empty cell, and a comment on a cell is left out. Empty cells at the end of a row and empty rows at the end of a sheet
 * are dropped.
 *
 * Repetitions (`table:number-columns-repeated`, `table:number-rows-repeated`) are never expanded in memory: an empty
 * run costs nothing unless content follows it, and every cell or row actually written counts against
 * {@see self::MAX_CELLS}, and every output byte against {@see self::MAX_BYTES}, before it is written. Raw text buffers have the same byte cap. Past a ceiling nothing more
 * is built, the XML is still read to its end (malformed XML is refused as such), and then the whole extraction is
 * refused ({@see SpreadsheetTooLarge}), never cut. Sheet names and cells are neutralized ({@see TextNeutralizer}).
 * A document with a DTD is refused: no entity is ever declared, expanded or loaded, and nothing is read from the network.
 */
final class OdsText {
	/** Most cells (and empty lines) a spreadsheet may expand to. */
	public const MAX_CELLS = 200000;

	/**
	 * Most bytes of text a spreadsheet may expand to: sixteen times the characters files_read returns, so four times
	 * that text even when every character takes four bytes. The truncation that follows never sees more.
	 */
	public const MAX_BYTES = 16 * \OCA\Mcp\Mcp\Resources\FileTextResource::MAX_CHARS;

	private const TABLE = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
	private const TEXT = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';
	private const OFFICE = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';

	/** Cells and empty lines written so far. */
	private int $cells = 0;

	/** Bytes of text written so far. */
	private int $bytes = 0;

	/** Whether a ceiling was passed: nothing more is built, the XML is still read to its end, then all is refused. */
	private bool $over = false;

	/**
	 * @param string $xml content.xml of the spreadsheet, in UTF-8, already within the zip-entry ceiling
	 * @return string the sheets as text
	 * @throws SpreadsheetTooLarge when the expanded sheets pass a cell or byte ceiling
	 * @throws \RuntimeException when the XML is not a readable spreadsheet
	 */
	public static function extract(string $xml): string {
		if (stripos($xml, '<!DOCTYPE') !== false) {
			throw new \RuntimeException('spreadsheet with a DTD');
		}
		$internal = libxml_use_internal_errors(true);
		libxml_clear_errors();
		$reader = new XMLReader();
		try {
			if (!$reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
				throw new \RuntimeException('unreadable spreadsheet');
			}
			$extractor = new self();
			$text = $extractor->sheets($reader);
			if (libxml_get_errors() !== []) {
				throw new \RuntimeException('malformed spreadsheet');
			}
			if ($extractor->over) {
				throw new SpreadsheetTooLarge();
			}
			return $text;
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors($internal);
		}
	}

	/**
	 * @param XMLReader $reader positioned before the document
	 * @return string every sheet, separated by a blank line
	 */
	private function sheets(XMLReader $reader): string {
		$sheets = '';
		while ($this->next($reader)) {
			if ($reader->nodeType === XMLReader::ELEMENT && $reader->namespaceURI === self::TABLE && $reader->localName === 'table') {
				$separator = $sheets === '' ? '' : "\n\n";
				if (!$this->count(0, strlen($separator))) {
					$sheet = $this->sheet($reader);
					if (!$this->over) {
						$sheets .= $separator . $sheet;
					}
				}
			}
		}
		return $sheets;
	}

	/**
	 * @param XMLReader $reader on a table:table element
	 * @return string "## name" and its rows
	 */
	private function sheet(XMLReader $reader): string {
		// XMLReader supplies the raw attribute. Check its length before normalizing it or building the heading.
		$name = (string)$reader->getAttributeNs('name', self::TABLE);
		if ($this->exceedsBuffer(3 + strlen($name))) {
			return '';
		}
		$sheet = '## ' . self::flat($name);
		unset($name);
		$this->count(0, strlen($sheet));
		if ($reader->isEmptyElement) {
			return $sheet;
		}
		$depth = $reader->depth;
		$pendingEmpty = 0;
		while ($this->next($reader) && !($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
			if ($reader->nodeType !== XMLReader::ELEMENT || $reader->namespaceURI !== self::TABLE || $reader->localName !== 'table-row') {
				continue;
			}
			$repeat = self::repeat($reader, 'number-rows-repeated');
			$row = $this->row($reader);
			if ($row === '') {
				$pendingEmpty += $repeat;
				continue;
			}
			// Empty rows between rows with content are kept, one line each, and they count; the first copy of the row
			// was counted while it was read.
			$extraCopies = $repeat - 1;
			$extraCells = $pendingEmpty + $extraCopies * (substr_count($row, "\t") + 1);
			$extraBytes = $pendingEmpty + $repeat + $extraCopies * strlen($row);
			if (!$this->count($extraCells, $extraBytes)) {
				$sheet .= str_repeat("\n", $pendingEmpty) . str_repeat("\n" . $row, $repeat);
			}
			$pendingEmpty = 0;
		}
		return $sheet;
	}

	/**
	 * @param XMLReader $reader on a table:table-row element
	 * @return string its cells joined by tabs, without the empty cells at its end; '' for an empty row
	 */
	private function row(XMLReader $reader): string {
		if ($reader->isEmptyElement) {
			return '';
		}
		$depth = $reader->depth;
		$row = '';
		$pendingEmpty = 0;
		while ($this->next($reader) && !($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
			if ($reader->nodeType !== XMLReader::ELEMENT || $reader->namespaceURI !== self::TABLE
				|| !in_array($reader->localName, ['table-cell', 'covered-table-cell'], true)) {
				continue;
			}
			$repeat = self::repeat($reader, 'number-columns-repeated');
			$text = $reader->localName === 'table-cell' ? $this->cell($reader) : $this->skip($reader);
			if ($text === '') {
				$pendingEmpty += $repeat;
				continue;
			}
			$tabs = $pendingEmpty + $repeat - ($row === '' ? 1 : 0);
			if (!$this->count($pendingEmpty + $repeat, $tabs + $repeat * strlen($text))) {
				$row .= str_repeat("\t", $tabs - ($repeat - 1)) . $text . str_repeat("\t" . $text, $repeat - 1);
			}
			$pendingEmpty = 0;
		}
		return $row;
	}

	/**
	 * @param XMLReader $reader on a table:table-cell element
	 * @return string the displayed text of the cell on one line
	 */
	private function cell(XMLReader $reader): string {
		if ($reader->isEmptyElement) {
			return '';
		}
		$depth = $reader->depth;
		$text = '';
		$current = null;
		while ($this->next($reader) && !($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
			if ($reader->nodeType === XMLReader::ELEMENT && $reader->namespaceURI === self::OFFICE && $reader->localName === 'annotation') {
				$this->skip($reader); // a comment on the cell is not what the cell shows
				continue;
			}
			if ($reader->namespaceURI === self::TEXT && in_array($reader->localName, ['p', 'h'], true)) {
				if ($reader->nodeType === XMLReader::ELEMENT) {
					$current = $reader->isEmptyElement ? null : '';
				} elseif ($reader->nodeType === XMLReader::END_ELEMENT && $current !== null) {
					$paragraph = trim($current);
					$current = null;
					if ($paragraph !== '') {
						$separator = $text === '' ? '' : ' / ';
						if (!$this->exceedsBuffer(strlen($text) + strlen($separator) + strlen($paragraph))) {
							$text .= $separator . $paragraph;
						}
					}
				}
				continue;
			}
			if ($current === null) {
				continue;
			}
			$fragment = match ($reader->nodeType) {
				XMLReader::TEXT, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::CDATA => $reader->value,
				XMLReader::ELEMENT => $reader->namespaceURI === self::TEXT ? $this->spacing($reader) : '',
				default => '',
			};
			if (!$this->exceedsBuffer(strlen($current) + strlen($fragment))) {
				$current .= $fragment;
			}
		}
		return $this->over ? '' : self::flat($text);
	}

	/** @param XMLReader $reader on a text element @return string its inline spacing */
	private function spacing(XMLReader $reader): string {
		return match ($reader->localName) {
			's' => str_repeat(' ', min(100, self::repeat($reader, 'c', self::TEXT))),
			'tab' => ' ',
			'line-break' => ' / ',
			default => '',
		};
	}

	/** @param int $bytes intermediate text bytes @return bool whether the buffer would exceed the byte ceiling */
	private function exceedsBuffer(int $bytes): bool {
		return $this->over = $bytes > self::MAX_BYTES;
	}

	/**
	 * @param XMLReader $reader on an element whose content is not shown
	 * @return string always '', after the element
	 */
	private function skip(XMLReader $reader): string {
		if (!$reader->isEmptyElement) {
			$depth = $reader->depth;
			while ($this->next($reader) && !($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
			}
		}
		return '';
	}

	/**
	 * @param XMLReader $reader the stream
	 * @return bool whether a node was read; libxml errors are collected and checked once at the end
	 */
	private function next(XMLReader $reader): bool {
		if ($this->over) {
			// Keep validating the XML, without asking for element names, values or attributes.
			while ($reader->read()) {
			}
			return false;
		}
		return $reader->read();
	}

	/**
	 * Counts what is about to be written, before it is built: past a ceiling nothing more is built, so neither repeated
	 * cells nor repeated rows are ever materialized beyond it.
	 *
	 * @param int $cells cells and empty lines about to be written
	 * @param int $bytes bytes of text about to be written, separators included
	 * @return bool whether a ceiling is passed (now or before), in which case the caller writes nothing
	 */
	private function count(int $cells, int $bytes): bool {
		if ($this->over || $bytes > self::MAX_BYTES - $this->bytes || $cells > self::MAX_CELLS - $this->cells) {
			return $this->over = true;
		}
		$this->cells += $cells;
		$this->bytes += $bytes;
		return false;
	}

	/**
	 * @param XMLReader $reader on the element
	 * @param string $attribute repetition attribute
	 * @param string $namespace namespace of the attribute
	 * @return int the repetition, capped above the largest usable run
	 */
	private static function repeat(XMLReader $reader, string $attribute, string $namespace = self::TABLE): int {
		$value = $reader->getAttributeNs($attribute, $namespace);
		return is_string($value) && ctype_digit($value) && (int)$value > 0 ? min(self::MAX_CELLS + 1, (int)$value) : 1;
	}

	/**
	 * @param string $text cell or sheet text
	 * @return string the same text on one line, neutralized: tabs and line breaks become spaces, bidi and controls go
	 */
	private static function flat(string $text): string {
		return trim(TextNeutralizer::clean((string)preg_replace('/[\t\r\n\x0C]+/', ' ', $text)));
	}
}
