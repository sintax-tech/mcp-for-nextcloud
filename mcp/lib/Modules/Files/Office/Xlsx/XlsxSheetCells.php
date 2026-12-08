<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use DOMDocument;
use DOMElement;

/**
 * The cells of one worksheet, found and written in place: a value replaces the content of the c element and keeps its
 * style (`s`); a new cell goes into its row in column order, the row is created in row order when missing, and the
 * dimension and the row spans grow to cover it. A new cell takes the style the row or the column gives it, as Excel does.
 */
final class XlsxSheetCells {
	/** @var array<int,DOMElement> rows by number */
	private array $rows = [];

	/**
	 * @param DOMDocument $sheet the parsed worksheet, changed in place
	 * @param DOMElement $data its sheetData
	 */
	private function __construct(private DOMDocument $sheet, private DOMElement $data) {
	}

	/**
	 * @param DOMDocument $sheet the parsed worksheet
	 * @param string $name the sheet name, for the refusal
	 * @return self its cells
	 * @throws XlsxRefusal when a row has no reference or the rows are out of order
	 */
	public static function of(DOMDocument $sheet, string $name): self {
		$data = $sheet->getElementsByTagNameNS(XlsxWorkbook::MAIN, 'sheetData')->item(0);
		if (!$data instanceof DOMElement) {
			throw new XlsxRefusal(XlsxRefusal::LAYOUT, $name);
		}
		$cells = new self($sheet, $data);
		$last = 0;
		foreach (self::children($data, 'row') as $row) {
			$number = $row->getAttribute('r');
			if (!ctype_digit($number) || (int)$number <= $last) {
				throw new XlsxRefusal(XlsxRefusal::LAYOUT, $name);
			}
			$last = (int)$number;
			$cells->rows[$last] = $row;
		}
		return $cells;
	}

	/**
	 * @param XlsxCellRef $ref a cell
	 * @return DOMElement|null its c element, null when the cell does not exist
	 * @throws XlsxRefusal when its row holds a cell without a reference or out of order
	 */
	public function find(XlsxCellRef $ref): ?DOMElement {
		$row = $this->rows[$ref->row] ?? null;
		if ($row === null) {
			return null;
		}
		$last = 0;
		$found = null;
		foreach (self::children($row, 'c') as $cell) {
			$at = XlsxCellRef::parse($cell->getAttribute('r'));
			if ($at === null || $at->row !== $ref->row || $at->column <= $last) {
				throw new XlsxRefusal(XlsxRefusal::LAYOUT, $ref->a1());
			}
			$last = $at->column;
			if ($at->column === $ref->column) {
				$found = $cell;
			}
		}
		return $found;
	}

	/**
	 * @param XlsxCellRef $ref the cell to write, already allowed by {@see XlsxSheetRules}
	 * @param XlsxCellValue $value its new value
	 */
	public function write(XlsxCellRef $ref, XlsxCellValue $value): void {
		$cell = $this->find($ref) ?? $this->create($ref);
		foreach (iterator_to_array($cell->childNodes) as $child) {
			if (!$child instanceof DOMElement || $child->localName !== 'extLst') {
				$cell->removeChild($child);
			}
		}
		$cell->removeAttribute('t');
		$extension = self::children($cell, 'extLst')[0] ?? null;
		if ($value->kind === XlsxCellValue::TEXT) {
			$cell->setAttribute('t', 'inlineStr');
			$text = $this->element('t');
			$text->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
			$text->appendChild($this->sheet->createTextNode(XlsxXstring::encode($value->stored)));
			$inline = $this->element('is');
			$inline->appendChild($text);
			$cell->insertBefore($inline, $extension);
			return;
		}
		if ($value->kind === XlsxCellValue::BOOLEAN) {
			$cell->setAttribute('t', 'b');
		}
		$stored = $this->element('v');
		$stored->appendChild($this->sheet->createTextNode($value->stored));
		$cell->insertBefore($stored, $extension);
	}

	/** @param list<XlsxCellRef> $refs the cells written; the declared dimension, when there is one, grows to hold them */
	public function widenDimension(array $refs): void {
		$dimension = $this->sheet->getElementsByTagNameNS(XlsxWorkbook::MAIN, 'dimension')->item(0);
		if (!$dimension instanceof DOMElement || ($range = XlsxCellRef::range($dimension->getAttribute('ref'))) === null) {
			return;
		}
		foreach ($refs as $ref) {
			$range = $ref->widen($range);
		}
		$dimension->setAttribute('ref', $range[0]->a1() === $range[1]->a1() ? $range[0]->a1() : $range[0]->a1() . ':' . $range[1]->a1());
	}

	/** @return string the worksheet as XML */
	public function xml(): string {
		return (string)$this->sheet->saveXML();
	}

	/**
	 * @param XlsxCellRef $ref a cell that does not exist yet
	 * @return DOMElement the new, empty c element in its place, with the style of its row or column
	 */
	private function create(XlsxCellRef $ref): DOMElement {
		$row = $this->rows[$ref->row] ?? $this->createRow($ref->row);
		$cell = $this->element('c');
		$cell->setAttribute('r', $ref->a1());
		$style = $row->getAttribute('customFormat') === '1' ? $row->getAttribute('s') : $this->columnStyle($ref->column);
		if ($style !== '' && $style !== '0') {
			$cell->setAttribute('s', $style);
		}
		$next = null;
		foreach (self::children($row, 'c') as $existing) {
			if ((XlsxCellRef::parse($existing->getAttribute('r'))?->column ?? 0) > $ref->column) {
				$next = $existing;
				break;
			}
		}
		$next ??= self::children($row, 'extLst')[0] ?? null;
		$row->insertBefore($cell, $next);
		$spans = explode(':', $row->getAttribute('spans'));
		if (count($spans) === 2 && ctype_digit($spans[0]) && ctype_digit($spans[1])) {
			$row->setAttribute('spans', min((int)$spans[0], $ref->column) . ':' . max((int)$spans[1], $ref->column));
		}
		return $cell;
	}

	/** @param int $number row number not present yet @return DOMElement the new row in its place */
	private function createRow(int $number): DOMElement {
		$row = $this->element('row');
		$row->setAttribute('r', (string)$number);
		$next = null;
		foreach ($this->rows as $at => $existing) {
			if ($at > $number) {
				$next = $existing;
				break;
			}
		}
		$this->data->insertBefore($row, $next);
		$this->rows[$number] = $row;
		ksort($this->rows);
		return $row;
	}

	/** @param int $column 1-based column @return string the style a col element gives it, '' when none */
	private function columnStyle(int $column): string {
		foreach ($this->sheet->getElementsByTagNameNS(XlsxWorkbook::MAIN, 'col') as $col) {
			if ($col instanceof DOMElement && (int)$col->getAttribute('min') <= $column && (int)$col->getAttribute('max') >= $column) {
				return $col->getAttribute('style');
			}
		}
		return '';
	}

	/** @param string $name local name @return DOMElement a SpreadsheetML element with the prefix sheetData uses */
	private function element(string $name): DOMElement {
		$prefix = $this->data->prefix;
		return $this->sheet->createElementNS(XlsxWorkbook::MAIN, $prefix === '' || $prefix === null ? $name : $prefix . ':' . $name);
	}

	/**
	 * @param DOMElement $parent an element
	 * @param string $name local name
	 * @return list<DOMElement> its SpreadsheetML children of that name, in order
	 */
	private static function children(DOMElement $parent, string $name): array {
		$out = [];
		foreach ($parent->childNodes as $child) {
			if ($child instanceof DOMElement && $child->namespaceURI === XlsxWorkbook::MAIN && $child->localName === $name) {
				$out[] = $child;
			}
		}
		return $out;
	}
}
