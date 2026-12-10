<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use OCA\Mcp\Modules\Files\Extraction\OdsText;
use OCA\Mcp\Modules\Files\Extraction\SpreadsheetTooLarge;
use OCA\Mcp\Modules\Files\Extraction\TextNeutralizer;
use XMLReader;

/**
 * The text of an XLSX workbook, in the shape of an ODS one ({@see OdsText}): `## <sheet>` per sheet in workbook order,
 * one line per row, cells separated by a tab, empty cells and rows at the end dropped, gaps between them kept.
 *
 * A cell shows its stored text: shared strings, inline strings, formula strings, TRUE/FALSE, error codes, numbers as
 * stored (a date is the serial number Excel keeps, in the 1900 or the 1904 date system; see {@see self::DATE_NOTE},
 * {@see self::DATE_NOTE_STRICT} and {@see self::DATE_NOTE_1904}) and a cell stored as a date (t="d") as its ISO date;
 * `_xHHHH_` escapes are decoded ({@see XlsxEscapes}). A line break inside a cell becomes " / " and a tab a space; sheet
 * names and cells are neutralized ({@see TextNeutralizer}). The workbook, its shared strings and its worksheets are
 * streamed, never loaded as a DOM;
 * every cell or empty line counts against {@see OdsText::MAX_CELLS} and every fragment, sheet name and shared string
 * against {@see OdsText::MAX_BYTES}, before it is kept. Past a ceiling nothing more is built and the whole text is
 * refused ({@see SpreadsheetTooLarge}), never cut.
 */
final class XlsxText {
	/** Note returned with the text of a transitional workbook on the default 1900 date system, Excel's legacy count. */
	public const DATE_NOTE = 'Numbers are shown as stored. Dates and times are serial numbers in the 1900 date system: serial 1 is '
		. '1900-01-01 and serial 60 is 1900-02-29, a day that never existed, so from serial 61 the date is 1899-12-30 plus the '
		. 'serial in days; the fraction is the time of day. Cells stored as dates (t="d") show their ISO date as stored.';
	/** Note returned with the text of a Strict workbook on the 1900 date system, which has no 1900-02-29. */
	public const DATE_NOTE_STRICT = 'Numbers are shown as stored. Dates and times are serial numbers in the 1900 date system of this '
		. 'Strict workbook: the date is 1899-12-30 plus the serial in days throughout (serial 1 is 1899-12-31 and serial 60 is '
		. '1900-02-28; there is no 1900-02-29), and the fraction is the time of day. Cells stored as dates (t="d") show their ISO '
		. 'date as stored.';
	/** Note returned with the text of a workbook on the 1904 date system (workbookPr date1904), transitional or Strict. */
	public const DATE_NOTE_1904 = 'Numbers are shown as stored. Dates and times are serial numbers in the 1904 date system of this '
		. 'workbook: the date is 1904-01-01 plus the serial in days, and the fraction is the time of day. Cells stored as dates '
		. '(t="d") show their ISO date as stored.';

	/** Cells and empty lines written so far. */
	private int $cells = 0;

	/** Bytes of text written so far. */
	private int $bytes = 0;

	/** Whether a ceiling was passed: nothing more is built, the parts are still read to their end, then all is refused. */
	private bool $over = false;

	/**
	 * @param OfficePackage $package the open workbook
	 * @return array{text:string,sheets:list<array{name:string,range:string|null,type:string}>,note:string} the text, the A1 range used by
	 *         each sheet and the date note of its conformance and date system ({@see self::DATE_NOTE},
	 *         {@see self::DATE_NOTE_STRICT} or {@see self::DATE_NOTE_1904})
	 * @throws OfficeRefusal when a part is missing or unsafe, or a shared-string cell resolves to no string
	 * @throws SpreadsheetTooLarge past the cell ceiling
	 */
	public static function extract(OfficePackage $package): array {
		$extractor = new self();
		$result = $extractor->workbook($package);
		if ($extractor->over) {
			throw new SpreadsheetTooLarge();
		}
		return $result;
	}

	/**
	 * @param OfficePackage $package the open workbook
	 * @return array{text:string,sheets:list<array{name:string,range:string|null,type:string}>,note:string}
	 */
	private function workbook(OfficePackage $package): array {
		$main = OfficePartKind::firstTarget($package->relationships(''), 'officeDocument') ?? throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'workbook');
		$rels = $package->relationships($main);
		$byId = array_column($rels, null, 'id');
		$shared = OfficePartKind::firstTarget($rels, 'sharedStrings');
		$strings = $shared === null ? null : XlsxSharedStrings::read($package->part($shared));
		if ($shared !== null && $strings === null) {
			$this->over = true;
		}
		$sections = [];
		$sheets = [];
		[$list, $note] = self::sheets($package->part($main));
		foreach ($list as [$name, $id]) {
			$name = self::flat($name);
			$this->count(0, strlen($name) + 5);
			// A worksheet is read; a chart or dialog sheet holds no cells and is listed by name; any other kind is refused.
			$rel = $byId[$id] ?? null;
			$kind = OfficePartKind::of($rel, [OfficePartKind::WORKSHEET, OfficePartKind::CHARTSHEET, OfficePartKind::DIALOGSHEET]) ?? OfficePartKind::WORKSHEET;
			$part = OfficePartKind::target($package, $rel, $kind, 'sheet');
			if ($kind === OfficePartKind::WORKSHEET) {
				[$rows, $range] = $this->sheet($package->part($part), $strings);
			} else {
				OfficePartKind::assertPart($package->part($part), $kind, 'sheet');
				[$rows, $range] = [[], null];
			}
			$sections[] = implode("\n", ['## ' . $name, ...$rows]);
			$sheets[] = ['name' => $name, 'range' => $range, 'type' => $kind];
		}
		return ['text' => implode("\n\n", $sections), 'sheets' => $sheets, 'note' => $note];
	}

	/**
	 * @param string $xml the workbook part, streamed like the sheets
	 * @return array{0:list<array{0:string,1:string}>,1:string} name and relationship id of each sheet, in workbook order,
	 *                                                          and the date note of its conformance and date system
	 */
	private static function sheets(string $xml): array {
		return OfficeXml::stream($xml, static function (XMLReader $reader): array {
			$sheets = [];
			$date1904 = false;
			$strict = false;
			while ($reader->read()) {
				if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 0) {
					OoxmlNamespaces::assertRoot($reader, OoxmlNamespaces::SPREADSHEET);
					$strict = OoxmlNamespaces::isStrict((string)$reader->namespaceURI, OoxmlNamespaces::SPREADSHEET);
				}
				if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'workbookPr' && OoxmlNamespaces::is((string)$reader->namespaceURI, OoxmlNamespaces::SPREADSHEET)) {
					// An xs:boolean: true or 1 once whitespace is collapsed (ST_OnOff's "on" is WordprocessingML, not this schema).
					$date1904 = in_array(trim((string)$reader->getAttribute('date1904'), " \t\r\n"), ['1', 'true'], true);
				}
				if ($reader->nodeType === XMLReader::ELEMENT && OoxmlNamespaces::is((string)$reader->namespaceURI, OoxmlNamespaces::SPREADSHEET) && $reader->localName === 'sheet') {
					if (count($sheets) >= OfficeLimits::MAX_ENTRIES) { // every sheet is a part: more cannot be real
						throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'sheets');
					}
					$sheets[] = [(string)$reader->getAttribute('name'), OoxmlNamespaces::relationshipId($reader)];
				}
			}
			// The 1904 system is the same in both conformances; the 1900 one differs (ECMA-376-1:2016 18.17.4.1).
			return [$sheets, $date1904 ? self::DATE_NOTE_1904 : ($strict ? self::DATE_NOTE_STRICT : self::DATE_NOTE)];
		});
	}

	/**
	 * @param string $xml worksheet part
	 * @param XlsxSharedStrings|null $strings shared strings, when present
	 * @return array{0:list<string>,1:string|null} the lines and the A1 range of the cells with content
	 */
	private function sheet(string $xml, ?XlsxSharedStrings $strings): array {
		return OfficeXml::stream($xml, function (XMLReader $reader) use ($strings): array {
			$lines = [];
			$lastRead = 0; // the last row element read, with or without text: numbers the next row without r
			$lastWritten = 0; // the last row written: the gap to the next written row is counted from it
			$bounds = null;
			while ($reader->read()) {
				if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 0) {
					OfficePartKind::assertRoot($reader, OfficePartKind::WORKSHEET, 'sheet');
				}
				if ($reader->nodeType !== XMLReader::ELEMENT || !OoxmlNamespaces::is((string)$reader->namespaceURI, OoxmlNamespaces::SPREADSHEET) || $reader->localName !== 'row') {
					continue;
				}
				$number = ctype_digit((string)$reader->getAttribute('r')) ? (int)$reader->getAttribute('r') : $lastRead + 1;
				$cells = $reader->isEmptyElement ? [] : $this->row($reader, $strings, $number);
				$repeated = $number <= $lastRead;
				$lastRead = max($lastRead, $number);
				if ($cells === [] || $repeated) {
					continue; // an empty row (a custom height, a style) keeps its place through the gap below
				}
				$width = max(array_keys($cells));
				$gap = $lines === [] ? 0 : $number - $lastWritten - 1;
				// The cell texts were counted fragment by fragment while read; the separators are counted here, before the
				// line is built, so a far column or a far row never materializes past a ceiling.
				if (!$this->count($gap + $width, $gap + $width)) {
					array_push($lines, ...array_fill(0, $gap, ''));
					$lines[] = implode("\t", array_map(static fn (int $col): string => $cells[$col] ?? '', range(1, $width)));
				}
				$bounds = [min($bounds[0] ?? $number, $number), min($bounds[1] ?? PHP_INT_MAX, min(array_keys($cells))),
					$number, max($bounds[3] ?? 0, $width)];
				$lastWritten = $number;
			}
			$range = $bounds === null ? null : XlsxCellRef::ref($bounds[1], $bounds[0]) . ':' . XlsxCellRef::ref($bounds[3], $bounds[2]);
			return [$lines, $range];
		});
	}

	/**
	 * @param XMLReader $reader on a row element
	 * @param XlsxSharedStrings|null $strings shared strings, when present
	 * @param int $number the row number
	 * @return array<int,string> non-empty cell text per 1-based column
	 */
	private function row(XMLReader $reader, ?XlsxSharedStrings $strings, int $number): array {
		$depth = $reader->depth;
		$cells = [];
		$column = 0;
		while ($reader->read() && !($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
			if ($reader->nodeType !== XMLReader::ELEMENT || !OoxmlNamespaces::is((string)$reader->namespaceURI, OoxmlNamespaces::SPREADSHEET) || $reader->localName !== 'c') {
				continue;
			}
			$column = XlsxCellRef::column((string)$reader->getAttribute('r')) ?? $column + 1;
			$type = (string)$reader->getAttribute('t');
			if ($reader->isEmptyElement && $type === 's' && !$this->over) { // a shared-string cell with no index resolves nothing
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'shared string');
			}
			$text = $reader->isEmptyElement ? '' : $this->value($reader, $type, $strings);
			// The cells of one row are kept until the row ends: each counts against the columns Excel has and the cell
			// ceiling before it is kept.
			if ($text !== '' && !$this->over && count($cells) < min(OfficeLimits::MAX_COLUMNS, OdsText::MAX_CELLS - $this->cells)) {
				$cells[$column] = $text;
			} elseif ($text !== '') {
				$this->over = true;
			}
		}
		return $cells;
	}

	/**
	 * @param XMLReader $reader on a c element with content
	 * @param string $type the t attribute
	 * @param XlsxSharedStrings|null $strings shared strings, when present
	 * @return string the text the cell stores
	 */
	private function value(XMLReader $reader, string $type, ?XlsxSharedStrings $strings): string {
		$depth = $reader->depth;
		$value = '';
		$inline = '';
		$in = null;
		while ($reader->read() && !($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
			if ($reader->nodeType === XMLReader::ELEMENT && OoxmlNamespaces::is((string)$reader->namespaceURI, OoxmlNamespaces::SPREADSHEET)) {
				if ($reader->localName === 'rPh') {
					$reader->isEmptyElement || $this->skip($reader); // a phonetic hint is not what the cell shows
				} elseif (in_array($reader->localName, ['v', 't'], true) && !$reader->isEmptyElement) {
					$in = $reader->localName;
				}
			} elseif ($reader->nodeType === XMLReader::END_ELEMENT && in_array($reader->localName, ['v', 't'], true)) {
				$in = null;
			} elseif ($in !== null && in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::CDATA], true)) {
				// Each fragment is counted before it is appended; the index of a shared string is not text of its own.
				$counted = $type === 's' && $in === 'v' ? $this->over : $this->count(0, strlen($reader->value));
				if (!$counted) {
					$in === 'v' ? $value .= $reader->value : $inline .= $reader->value;
				}
			}
		}
		if ($type === 's') {
			if ($this->over) { // past a ceiling the workbook is refused as too large; nothing more is resolved
				return '';
			}
			// An index that resolves to no shared string (no table, past it, or not an index) refuses: never an empty cell.
			$index = trim($value);
			if (!ctype_digit($index) || ($shared = $strings?->at((int)$index)) === null) {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'shared string');
			}
			if ($this->count(0, strlen($shared))) {
				return '';
			}
		}
		return self::flat(match ($type) {
			's' => isset($shared) ? $shared : '',
			'inlineStr' => XlsxEscapes::decode($inline),
			'str' => XlsxEscapes::decode($value),
			'b' => trim($value) === '1' ? 'TRUE' : (trim($value) === '0' ? 'FALSE' : $value),
			default => $value,
		});
	}

	/** @param XMLReader $reader on an element whose content is skipped */
	private function skip(XMLReader $reader): void {
		$depth = $reader->depth;
		while ($reader->read() && !($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
		}
	}

	/**
	 * Counts what is about to be written, before it is built, against the cell and byte ceilings of {@see OdsText}.
	 *
	 * @param int $cells cells and empty lines about to be written
	 * @param int $bytes bytes of text about to be written, separators included
	 * @return bool whether a ceiling is passed (now or before), in which case the caller writes nothing
	 */
	private function count(int $cells, int $bytes): bool {
		$this->cells += $cells;
		$this->bytes += $bytes;
		if ($this->cells > OdsText::MAX_CELLS || $this->bytes > OdsText::MAX_BYTES) {
			$this->over = true;
		}
		return $this->over;
	}

	/** @param string $text cell or sheet text @return string on one line, neutralized: breaks become " / ", tabs spaces */
	private static function flat(string $text): string {
		return trim(TextNeutralizer::clean((string)preg_replace(['/\r\n|\r|\n|\x0C/', '/\t/'], [' / ', ' '], $text)));
	}
}
