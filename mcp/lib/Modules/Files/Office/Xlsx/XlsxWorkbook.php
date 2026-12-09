<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use DOMElement;
use OCA\Mcp\Modules\Files\Office\OfficePackage;
use OCA\Mcp\Modules\Files\Office\OfficePartKind;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use OCA\Mcp\Modules\Files\Office\OoxmlNamespaces;
use XMLReader;

/**
 * The workbook part of an XLSX and what an edit needs from it: the worksheet part of a sheet found by name through the
 * workbook relationships, and the workbook with the request to recalculate every formula when it is next opened
 * (`calcPr fullCalcOnLoad="1"`). The workbook and its relationships pass {@see XlsxPartBudget} first; the sheets are read
 * by streaming, and only the calcPr change holds the (bounded) workbook as a tree.
 */
final class XlsxWorkbook {
	/** SpreadsheetML (transitional) namespace. */
	public const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	/** Relationship namespace of r:id attributes. */
	public const DOC = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	/** Elements of a workbook that come after calcPr, in schema order. */
	private const AFTER_CALC = ['oleSize', 'customWorkbookViews', 'pivotCaches', 'smartTagPr', 'smartTagTypes', 'webPublishing',
		'fileRecoveryPr', 'webPublishObjects', 'extLst'];

	/**
	 * @param string $part the workbook part name
	 * @param string $xml the workbook part, within its ceilings
	 * @param list<array{name:string,id:string}> $sheets the sheets in workbook order
	 * @param array<string,array{id:string,type:string,target:string,external:bool}> $rels relationships of the workbook, by id
	 * @param OfficePackage $package the open package, to check what a sheet relationship leads to
	 * @param int $nodes nodes of the workbook part, which {@see XlsxEditBudget} weighs for the tree of the calcPr change
	 */
	private function __construct(public readonly string $part, private string $xml, private array $sheets, private array $rels, private OfficePackage $package,
		public readonly int $nodes) {
	}

	/**
	 * @param OfficePackage $package the open package
	 * @return self its workbook
	 * @throws OfficeRefusal when it has no transitional SpreadsheetML workbook
	 * @throws XlsxRefusal when the workbook or a relationship part passes its ceiling, or the workbook is Strict Open XML
	 */
	public static function of(OfficePackage $package): self {
		$part = OfficePartKind::firstTarget(XlsxPartBudget::relationships($package, ''), 'officeDocument');
		$measured = $part === null ? null : XlsxPartBudget::measured($package, $part);
		if ($part === null || $measured === null) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'workbook');
		}
		[$xml, $nodes] = $measured;
		$sheets = OfficeXml::stream($xml, static function (XMLReader $reader): ?array {
			$sheets = [];
			$root = true;
			while ($reader->read()) {
				if ($reader->nodeType !== XMLReader::ELEMENT) {
					continue;
				}
				if ($root) {
					// Strict SpreadsheetML is read by files_read, but this editor writes the transitional vocabulary only.
					if (OoxmlNamespaces::isStrict((string)$reader->namespaceURI, OoxmlNamespaces::SPREADSHEET)) {
						throw new XlsxRefusal(XlsxRefusal::STRICT);
					}
					if ($reader->namespaceURI !== self::MAIN || $reader->localName !== 'workbook') {
						return null;
					}
					$root = false;
				} elseif ($reader->namespaceURI === self::MAIN && $reader->localName === 'sheet') {
					$sheets[] = ['name' => (string)$reader->getAttribute('name'), 'id' => (string)$reader->getAttributeNs('id', self::DOC)];
				}
			}
			return $sheets;
		});
		if ($sheets === null) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'workbook namespace');
		}
		$rels = [];
		foreach (XlsxPartBudget::relationships($package, $part) as $rel) {
			$rels[$rel['id']] ??= $rel;
		}
		return new self($part, $xml, $sheets, $rels, $package, $nodes);
	}

	/**
	 * @param string $name the sheet name as the caller wrote it; an exact match wins, then the single one that differs
	 *                     only by case (Excel never holds two such names)
	 * @return array{name:string,part:string} the sheet name as stored and its worksheet part
	 * @throws XlsxRefusal when no sheet has that name, or it is a chart or dialog sheet
	 * @throws OfficeRefusal when its relationship has another type, is external, or leads to a part that is missing or
	 *         declared with another content type
	 */
	public function sheet(string $name): array {
		$found = null;
		foreach ($this->sheets as $sheet) {
			if ($sheet['name'] === $name) {
				$found = $sheet;
				break;
			}
			if ($found === null && mb_strtolower($sheet['name']) === mb_strtolower($name)) {
				$found = $sheet;
			}
		}
		$rel = $found === null ? null : ($this->rels[$found['id']] ?? null);
		if ($found === null || $rel === null) {
			throw new XlsxRefusal(XlsxRefusal::NO_SHEET, $name);
		}
		// The type is compared by its whole URI, transitional or Strict; a chart or dialog sheet has no cells to write,
		// and any other type is a package this editor does not trust.
		$kind = OfficePartKind::of($rel, [OfficePartKind::WORKSHEET, OfficePartKind::CHARTSHEET, OfficePartKind::DIALOGSHEET]);
		if ($kind === OfficePartKind::CHARTSHEET || $kind === OfficePartKind::DIALOGSHEET) {
			throw new XlsxRefusal(XlsxRefusal::NOT_WORKSHEET, $found['name']);
		}
		// Internal, present, and declared with the worksheet content type, or the package is malformed.
		OfficePartKind::target($this->package, $rel, OfficePartKind::WORKSHEET, 'sheet');
		return ['name' => $found['name'], 'part' => $rel['target']];
	}

	/**
	 * @param OfficePackage $package the open package
	 * @return string|null the shared strings part, null when the workbook has none
	 */
	public function sharedStrings(OfficePackage $package): ?string {
		$part = OfficePartKind::firstTarget(array_values($this->rels), 'sharedStrings');
		return $part !== null && $package->has($part) ? $part : null;
	}

	/** @return int bytes of the workbook part */
	public function bytes(): int {
		return strlen($this->xml);
	}

	/** @return string the workbook asking Excel, LibreOffice and the Nextcloud editor to recalculate on open */
	public function withFullCalcOnLoad(): string {
		$dom = OfficeXml::dom($this->xml);
		$root = $dom->documentElement ?? throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'workbook');
		$calc = null;
		foreach ($root->childNodes as $child) {
			if ($child instanceof DOMElement && $child->namespaceURI === self::MAIN && $child->localName === 'calcPr') {
				$calc = $child;
			}
		}
		if ($calc === null) {
			$calc = $dom->createElementNS(self::MAIN, $root->prefix === '' || $root->prefix === null ? 'calcPr' : $root->prefix . ':calcPr');
			$root->insertBefore($calc, self::firstAfterCalc($root));
		}
		$calc->setAttribute('fullCalcOnLoad', '1');
		return (string)$dom->saveXML();
	}

	/** @param DOMElement $root the workbook element @return DOMElement|null the first child that schema puts after calcPr */
	private static function firstAfterCalc(DOMElement $root): ?DOMElement {
		foreach ($root->childNodes as $child) {
			if ($child instanceof DOMElement && in_array($child->localName, self::AFTER_CALC, true)) {
				return $child;
			}
		}
		return null;
	}
}
