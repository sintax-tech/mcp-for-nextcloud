<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use DOMDocument;
use DOMElement;
use OCA\Mcp\Modules\Files\Office\OfficePackage;
use OCA\Mcp\Modules\Files\Office\OfficePartKind;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use XMLReader;

/**
 * What a worksheet forbids an edit to touch, decided before any change: a protected sheet, a sheet holding a pivot
 * table, a cell with a formula or inside an array formula, a merged cell that is not the anchor, a header or totals
 * cell of a table (its column names and totals belong to the table definition), and a cell carrying rich value
 * metadata. Data cells of a table stay editable: the table part does not store them.
 */
final class XlsxSheetRules {
	/**
	 * @param array<string,true> $inArray the edited cells, by A1 reference, that lie inside an array formula
	 * @param array<string,true> $merged the edited cells that lie inside a merged range and are not its anchor
	 * @param list<array{0:XlsxCellRef,1:XlsxCellRef}> $tableEdges header and totals rows of each table
	 */
	private function __construct(private array $inArray, private array $merged, private array $tableEdges) {
	}

	/**
	 * @param OfficePackage $package the open package
	 * @param string $part the worksheet part
	 * @param string $name the sheet name, for the refusal
	 * @param DOMDocument $sheet the parsed worksheet
	 * @param list<XlsxCellRef> $refs the cells the edit writes: the merges and array formulas are walked on the tree and
	 *                                only a verdict per edited cell is kept, so a sheet of many merges costs no more than its tree
	 * @return self the rules of that sheet
	 * @throws XlsxRefusal when the sheet is protected or holds a pivot table
	 * @throws \OCA\Mcp\Modules\Files\Office\OfficeRefusal when a table part is unsafe
	 */
	public static function of(OfficePackage $package, string $part, string $name, DOMDocument $sheet, array $refs): self {
		foreach ($sheet->getElementsByTagNameNS(XlsxWorkbook::MAIN, 'sheetProtection') as $protection) {
			if ($protection instanceof DOMElement && in_array(strtolower($protection->getAttribute('sheet')), ['1', 'true'], true)) {
				throw new XlsxRefusal(XlsxRefusal::PROTECTED, $name);
			}
		}
		$edges = [];
		foreach (XlsxPartBudget::relationships($package, $part) as $rel) {
			if ($rel['external']) {
				continue;
			}
			// Types compare by their whole URI, transitional or Strict.
			if (OfficePartKind::firstTarget([$rel], 'pivotTable') !== null) {
				throw new XlsxRefusal(XlsxRefusal::PIVOT, $name);
			}
			if (OfficePartKind::firstTarget([$rel], 'table') !== null && ($table = XlsxPartBudget::read($package, $rel['target'])) !== null) {
				array_push($edges, ...self::tableEdges($table));
			}
		}
		$merged = [];
		foreach (self::elements($sheet, 'mergeCell') as $merge) {
			if (($range = XlsxCellRef::range($merge->getAttribute('ref'))) !== null) {
				foreach ($refs as $ref) {
					if ($ref->inside($range) && ($ref->column !== $range[0]->column || $ref->row !== $range[0]->row)) {
						$merged[$ref->a1()] = true;
					}
				}
			}
		}
		$inArray = [];
		foreach (self::elements($sheet, 'f') as $formula) {
			if ($formula->getAttribute('t') === 'array'
				&& ($range = XlsxCellRef::range($formula->getAttribute('ref'))) !== null) {
				foreach ($refs as $ref) {
					if ($ref->inside($range)) {
						$inArray[$ref->a1()] = true;
					}
				}
			}
		}
		return new self($inArray, $merged, $edges);
	}

	/**
	 * @param DOMDocument $sheet the parsed worksheet
	 * @param string $name SpreadsheetML local name
	 * @return \Generator<int,DOMElement> matching elements in document order
	 */
	private static function elements(DOMDocument $sheet, string $name): \Generator {
		// Walk once instead of indexing a live DOMNodeList, which repeatedly rescans dense sheets on older PHP.
		$root = $sheet->documentElement;
		$node = $root;
		while ($node !== null) {
			if ($node instanceof DOMElement && $node->localName === $name && $node->namespaceURI === XlsxWorkbook::MAIN) {
				yield $node;
			}
			if ($node->firstChild !== null) {
				$node = $node->firstChild;
				continue;
			}
			while ($node !== $root && $node->nextSibling === null) {
				$node = $node->parentNode;
			}
			$node = $node === $root ? null : $node->nextSibling;
		}
	}

	/**
	 * @param XlsxCellRef $ref the cell to write
	 * @param DOMElement|null $cell its c element, null when it does not exist yet
	 * @throws XlsxRefusal when this cell may not be written
	 */
	public function assertWritable(XlsxCellRef $ref, ?DOMElement $cell): void {
		if ($cell !== null) {
			foreach ($cell->childNodes as $child) {
				if ($child instanceof DOMElement && $child->localName === 'f') {
					throw new XlsxRefusal(XlsxRefusal::FORMULA, $ref->a1());
				}
			}
			if ($cell->hasAttribute('cm') || $cell->hasAttribute('vm')) {
				throw new XlsxRefusal(XlsxRefusal::METADATA, $ref->a1());
			}
		}
		if (isset($this->inArray[$ref->a1()])) {
			throw new XlsxRefusal(XlsxRefusal::FORMULA, $ref->a1());
		}
		if (isset($this->merged[$ref->a1()])) {
			throw new XlsxRefusal(XlsxRefusal::MERGED, $ref->a1());
		}
		foreach ($this->tableEdges as $range) {
			if ($ref->inside($range)) {
				throw new XlsxRefusal(XlsxRefusal::TABLE, $ref->a1());
			}
		}
	}

	/**
	 * @param string $table a table part, within {@see XlsxPartBudget}; only its root element is read
	 * @return list<array{0:XlsxCellRef,1:XlsxCellRef}> its header rows and its totals rows
	 */
	private static function tableEdges(string $table): array {
		$root = OfficeXml::stream($table, static function (XMLReader $reader): ?array {
			while ($reader->read()) {
				if ($reader->nodeType === XMLReader::ELEMENT) {
					return ['ref' => (string)$reader->getAttribute('ref'), 'header' => $reader->getAttribute('headerRowCount'),
						'totals' => (string)$reader->getAttribute('totalsRowCount')];
				}
			}
			return null;
		});
		$range = $root === null ? null : XlsxCellRef::range($root['ref']);
		if ($root === null || $range === null) {
			return [];
		}
		$header = $root['header'] !== null ? max(0, (int)$root['header']) : 1;
		$totals = max(0, (int)$root['totals']);
		$edges = [];
		[$from, $to] = $range;
		if ($header > 0) {
			$edges[] = XlsxCellRef::range($from->a1() . ':' . XlsxCellRef::letters($to->column) . min($to->row, $from->row + $header - 1));
		}
		if ($totals > 0) {
			$edges[] = XlsxCellRef::range(XlsxCellRef::letters($from->column) . max($from->row, $to->row - $totals + 1) . ':' . $to->a1());
		}
		return array_values(array_filter($edges));
	}
}
