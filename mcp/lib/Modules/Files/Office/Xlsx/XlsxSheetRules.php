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
use OCA\Mcp\Modules\Files\Office\OfficeXml;

/**
 * What a worksheet forbids an edit to touch, decided before any change: a protected sheet, a sheet holding a pivot
 * table, a cell with a formula or inside an array formula, a merged cell that is not the anchor, a header or totals
 * cell of a table (its column names and totals belong to the table definition), and a cell carrying rich value
 * metadata. Data cells of a table stay editable: the table part does not store them.
 */
final class XlsxSheetRules {
	/**
	 * @param list<array{0:XlsxCellRef,1:XlsxCellRef}> $merges merged ranges
	 * @param list<array{0:XlsxCellRef,1:XlsxCellRef}> $arrays ranges of array formulas
	 * @param list<array{0:XlsxCellRef,1:XlsxCellRef}> $tableEdges header and totals rows of each table
	 */
	private function __construct(private array $merges, private array $arrays, private array $tableEdges) {
	}

	/**
	 * @param OfficePackage $package the open package
	 * @param string $part the worksheet part
	 * @param string $name the sheet name, for the refusal
	 * @param DOMDocument $sheet the parsed worksheet
	 * @return self the rules of that sheet
	 * @throws XlsxRefusal when the sheet is protected or holds a pivot table
	 * @throws \OCA\Mcp\Modules\Files\Office\OfficeRefusal when a table part is unsafe
	 */
	public static function of(OfficePackage $package, string $part, string $name, DOMDocument $sheet): self {
		foreach ($sheet->getElementsByTagNameNS(XlsxWorkbook::MAIN, 'sheetProtection') as $protection) {
			if ($protection instanceof DOMElement && in_array(strtolower($protection->getAttribute('sheet')), ['1', 'true'], true)) {
				throw new XlsxRefusal(XlsxRefusal::PROTECTED, $name);
			}
		}
		$edges = [];
		foreach ($package->relationships($part) as $rel) {
			if ($rel['external']) {
				continue;
			}
			if (str_ends_with($rel['type'], '/pivotTable')) {
				throw new XlsxRefusal(XlsxRefusal::PIVOT, $name);
			}
			if (str_ends_with($rel['type'], '/table') && $package->has($rel['target'])) {
				array_push($edges, ...self::tableEdges(OfficeXml::dom($package->part($rel['target']))));
			}
		}
		$merges = [];
		foreach ($sheet->getElementsByTagNameNS(XlsxWorkbook::MAIN, 'mergeCell') as $merge) {
			if ($merge instanceof DOMElement && ($range = XlsxCellRef::range($merge->getAttribute('ref'))) !== null) {
				$merges[] = $range;
			}
		}
		$arrays = [];
		foreach ($sheet->getElementsByTagNameNS(XlsxWorkbook::MAIN, 'f') as $formula) {
			if ($formula instanceof DOMElement && $formula->getAttribute('t') === 'array'
				&& ($range = XlsxCellRef::range($formula->getAttribute('ref'))) !== null) {
				$arrays[] = $range;
			}
		}
		return new self($merges, $arrays, $edges);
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
		foreach ($this->arrays as $range) {
			if ($ref->inside($range)) {
				throw new XlsxRefusal(XlsxRefusal::FORMULA, $ref->a1());
			}
		}
		foreach ($this->merges as $range) {
			if ($ref->inside($range) && ($ref->column !== $range[0]->column || $ref->row !== $range[0]->row)) {
				throw new XlsxRefusal(XlsxRefusal::MERGED, $ref->a1());
			}
		}
		foreach ($this->tableEdges as $range) {
			if ($ref->inside($range)) {
				throw new XlsxRefusal(XlsxRefusal::TABLE, $ref->a1());
			}
		}
	}

	/**
	 * @param DOMDocument $table a table part
	 * @return list<array{0:XlsxCellRef,1:XlsxCellRef}> its header rows and its totals rows
	 */
	private static function tableEdges(DOMDocument $table): array {
		$root = $table->documentElement;
		$range = $root === null ? null : XlsxCellRef::range($root->getAttribute('ref'));
		if ($root === null || $range === null) {
			return [];
		}
		$header = $root->hasAttribute('headerRowCount') ? max(0, (int)$root->getAttribute('headerRowCount')) : 1;
		$totals = max(0, (int)$root->getAttribute('totalsRowCount'));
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
