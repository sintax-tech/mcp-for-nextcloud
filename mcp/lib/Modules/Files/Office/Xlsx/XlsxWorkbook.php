<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use DOMElement;
use OCA\Mcp\Modules\Files\Office\OfficePackage;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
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
	 * @param array<string,array{type:string,target:string}> $rels internal relationships of the workbook, by id
	 */
	private function __construct(public readonly string $part, private string $xml, private array $sheets, private array $rels) {
	}

	/**
	 * @param OfficePackage $package the open package
	 * @return self its workbook
	 * @throws OfficeRefusal when it has no transitional SpreadsheetML workbook
	 * @throws XlsxRefusal when the workbook or a relationship part passes its ceiling
	 */
	public static function of(OfficePackage $package): self {
		$part = null;
		foreach (XlsxPartBudget::relationships($package, '') as $rel) {
			if (!$rel['external'] && str_ends_with($rel['type'], '/officeDocument')) {
				$part = $rel['target'];
				break;
			}
		}
		$xml = $part === null ? null : XlsxPartBudget::read($package, $part);
		if ($part === null || $xml === null) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'workbook');
		}
		$sheets = OfficeXml::stream($xml, static function (XMLReader $reader): ?array {
			$sheets = [];
			$root = true;
			while ($reader->read()) {
				if ($reader->nodeType !== XMLReader::ELEMENT) {
					continue;
				}
				if ($root) {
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
			if (!$rel['external']) {
				$rels[$rel['id']] = ['type' => $rel['type'], 'target' => $rel['target']];
			}
		}
		return new self($part, $xml, $sheets, $rels);
	}

	/**
	 * @param string $name the sheet name as the caller wrote it; an exact match wins, then the single one that differs
	 *                     only by case (Excel never holds two such names)
	 * @return array{name:string,part:string} the sheet name as stored and its worksheet part
	 * @throws XlsxRefusal when no sheet has that name, or it is not a worksheet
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
		if (!str_ends_with($rel['type'], '/worksheet')) {
			throw new XlsxRefusal(XlsxRefusal::NOT_WORKSHEET, $found['name']);
		}
		return ['name' => $found['name'], 'part' => $rel['target']];
	}

	/**
	 * @param OfficePackage $package the open package
	 * @return string|null the shared strings part, null when the workbook has none
	 */
	public function sharedStrings(OfficePackage $package): ?string {
		foreach ($this->rels as $rel) {
			if (str_ends_with($rel['type'], '/sharedStrings') && $package->has($rel['target'])) {
				return $rel['target'];
			}
		}
		return null;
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
