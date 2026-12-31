<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use DOMDocument;
use OCA\Mcp\Modules\Files\Office\OfficePackage;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Office\OfficeXml;

/**
 * Applies cell values to one sheet of an open XLSX, in memory: every cell is checked against {@see XlsxSheetRules}
 * before the first one is written, so a refusal leaves nothing half done. The result holds the new worksheet and the
 * workbook asking for a full recalculation on open, and each cell before and after. Nothing reaches Files here.
 */
final class XlsxCellEdits {
	/** Static editing only. */
	private function __construct() {
	}

	/**
	 * @param OfficePackage $package the open workbook
	 * @param string $sheet the sheet name the caller gave
	 * @param list<array{0:XlsxCellRef,1:XlsxCellValue}> $cells distinct cells and their new values
	 * @param XlsxEditBudget $budget the cost model of the call, checked before the tree is built and for the sheet written
	 * @return array{sheet:string,changes:array<string,string>,cells:list<array{cell:string,before:array{kind:string,value:string,length:int,truncated:bool,digest:string},after:array{kind:string,value:string,length:int,truncated:bool,digest:string}}>}
	 *         the sheet name as stored, the new parts, and each cell before and after
	 * @throws XlsxRefusal when the sheet or a cell may not be written
	 * @throws OfficeRefusal when the workbook is malformed or unsafe
	 */
	public static function apply(OfficePackage $package, string $sheet, array $cells, XlsxEditBudget $budget): array {
		$workbook = XlsxWorkbook::of($package);
		$budget = $budget->withWorkbook($workbook->bytes(), $workbook->nodes);
		$refs = array_column($cells, 0);
		[$name, $part, $dom, $shared] = self::worksheet($package, $workbook, $sheet, $refs, $budget);
		$rules = XlsxSheetRules::of($package, $part, $name, $dom, $refs);
		$grid = XlsxSheetCells::of($dom, $name, $refs);
		$found = [];
		foreach ($cells as $index => [$ref]) {
			$found[$index] = $grid->find($ref);
			$rules->assertWritable($ref, $found[$index]);
		}
		$out = [];
		foreach ($cells as $index => [$ref, $value]) {
			$out[] = ['cell' => $ref->a1(), 'before' => XlsxCellReading::read($found[$index], $shared),
				'after' => XlsxCellShown::of($value->kind, $value->display())];
			$grid->write($ref, $value);
		}
		$grid->widenDimension($refs);
		$temp = tmpfile();
		if ($temp === false) {
			throw new \RuntimeException('Cannot create temporary worksheet');
		}
		try {
			$grid->saveXml(stream_get_meta_data($temp)['uri']);
			// Drop the tree before loading the serialized worksheet back into memory.
			unset($grid, $rules, $found, $dom, $shared);
			$xml = stream_get_contents($temp);
			if ($xml === false) {
				throw new \RuntimeException('Cannot read temporary worksheet');
			}
		} finally {
			fclose($temp);
		}
		$budget->assertFits(strlen($xml), XlsxSheetSize::assertResult($xml, $name), 0, $name);
		XlsxWrittenCells::assertMatches($xml, $cells);
		return ['sheet' => $name, 'changes' => [$part => $xml, $workbook->part => $workbook->withFullCalcOnLoad()], 'cells' => $out];
	}

	/**
	 * Reads cells back from a package, for the receipt.
	 *
	 * @param OfficePackage $package the open workbook
	 * @param string $sheet the sheet name as stored
	 * @param list<XlsxCellRef> $refs cells to read
	 * @return array<string,array{kind:string,value:string,length:int,truncated:bool,digest:string}> what each cell
	 *         stores, by A1 reference
	 * @throws XlsxRefusal|OfficeRefusal when the sheet cannot be read
	 */
	public static function read(OfficePackage $package, string $sheet, array $refs): array {
		$workbook = XlsxWorkbook::of($package);
		[$name, , $dom, $shared] = self::worksheet($package, $workbook, $sheet, $refs);
		$grid = XlsxSheetCells::of($dom, $name, $refs);
		$found = [];
		foreach ($refs as $index => $ref) {
			$found[$index] = $grid->find($ref);
		}
		$out = [];
		foreach ($refs as $index => $ref) {
			$out[$ref->a1()] = XlsxCellReading::read($found[$index], $shared);
		}
		return $out;
	}

	/**
	 * The worksheet as a tree, and the shared strings its cells point to. The shared strings are looked up by streaming
	 * the part before the tree is built and released before it, so their costs never add up.
	 *
	 * @param OfficePackage $package the open workbook
	 * @param XlsxWorkbook $workbook its workbook
	 * @param string $sheet the sheet name
	 * @param list<XlsxCellRef> $refs the cells the edit or the receipt reads
	 * @param XlsxEditBudget|null $budget the cost model of an edit, null for the receipt, which reads a sheet an edit admitted
	 * @return array{0:string,1:string,2:DOMDocument,3:array<int,array{kind:string,value:string,length:int,truncated:bool,digest:string}>}
	 *         the stored name, the worksheet part, its tree and the shared strings of those cells by index
	 * @throws XlsxRefusal when there is no such worksheet or it passes a ceiling of {@see XlsxSheetSize}
	 */
	private static function worksheet(OfficePackage $package, XlsxWorkbook $workbook, string $sheet, array $refs, ?XlsxEditBudget $budget = null): array {
		['name' => $name, 'part' => $part] = $workbook->sheet($sheet);
		if (!$package->has($part)) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'worksheet');
		}
		foreach ($package->entries() as $entry) {
			if ($entry['name'] === $part && $entry['size'] > XlsxSheetSize::MAX_BYTES) {
				throw new XlsxRefusal(XlsxRefusal::SHEET_TOO_LARGE, $name);
			}
		}
		$xml = $package->part($part);
		$nodes = XlsxSheetSize::assertEditable($xml, $name);
		$indexes = XlsxCellReading::sharedIndexes($xml, $refs);
		// The whole call is weighed before the shared strings are read and the tree is built.
		$budget?->assertFits(strlen($xml), $nodes, $indexes === [] ? 0 : self::sharedBytes($package, $workbook), $name);
		$shared = self::shared($package, $workbook, $indexes);
		$dom = OfficeXml::dom($xml);
		unset($xml);
		if ($dom->documentElement?->namespaceURI !== XlsxWorkbook::MAIN) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'worksheet namespace');
		}
		return [$name, $part, $dom, $shared];
	}

	/**
	 * @param OfficePackage $package the open workbook
	 * @param XlsxWorkbook $workbook its workbook
	 * @return int the size of its shared strings part as the package lists it, 0 when it has none
	 */
	private static function sharedBytes(OfficePackage $package, XlsxWorkbook $workbook): int {
		$part = $workbook->sharedStrings($package);
		foreach ($package->entries() as $entry) {
			if ($entry['name'] === $part) {
				return $entry['size'];
			}
		}
		return 0;
	}

	/**
	 * @param OfficePackage $package the open workbook
	 * @param XlsxWorkbook $workbook its workbook
	 * @param list<int> $indexes shared string indexes wanted
	 * @return array<int,array{kind:string,value:string,length:int,truncated:bool,digest:string}> those shared strings; the
	 *         part is read here and released on return
	 * @throws XlsxRefusal when the shared strings part passes {@see XlsxCellReading::MAX_SHARED_PART_BYTES}
	 */
	private static function shared(OfficePackage $package, XlsxWorkbook $workbook, array $indexes): array {
		$part = $indexes === [] ? null : $workbook->sharedStrings($package);
		if ($part === null) {
			return [];
		}
		foreach ($package->entries() as $entry) {
			if ($entry['name'] === $part && $entry['size'] > XlsxCellReading::MAX_SHARED_PART_BYTES) {
				throw new XlsxRefusal(XlsxRefusal::PART_TOO_LARGE);
			}
		}
		$xml = $package->part($part);
		XlsxPartBudget::assertFewMarkup($xml, new XlsxRefusal(XlsxRefusal::PART_TOO_LARGE));
		return XlsxCellReading::shared($xml, $indexes);
	}
}
