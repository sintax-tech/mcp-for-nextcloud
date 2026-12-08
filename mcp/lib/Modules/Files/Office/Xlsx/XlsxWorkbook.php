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
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Office\OfficeXml;

/**
 * The workbook part of an XLSX and what an edit needs from it: the worksheet part of a sheet found by name through the
 * workbook relationships, the parts that sheet points to (tables, pivot tables), and the workbook with the request to
 * recalculate every formula when it is next opened (`calcPr fullCalcOnLoad="1"`).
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
	 * @param DOMDocument $dom the parsed workbook
	 * @param array<string,array{type:string,target:string}> $rels internal relationships of the workbook, by id
	 */
	private function __construct(public readonly string $part, private DOMDocument $dom, private array $rels) {
	}

	/**
	 * @param OfficePackage $package the open package
	 * @return self its workbook
	 * @throws OfficeRefusal when it has no transitional SpreadsheetML workbook
	 */
	public static function of(OfficePackage $package): self {
		$part = null;
		foreach ($package->relationships('') as $rel) {
			if (!$rel['external'] && str_ends_with($rel['type'], '/officeDocument')) {
				$part = $rel['target'];
				break;
			}
		}
		if ($part === null || !$package->has($part)) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'workbook');
		}
		$dom = OfficeXml::dom($package->part($part));
		if ($dom->documentElement?->namespaceURI !== self::MAIN || $dom->documentElement->localName !== 'workbook') {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'workbook namespace');
		}
		$rels = [];
		foreach ($package->relationships($part) as $rel) {
			if (!$rel['external']) {
				$rels[$rel['id']] = ['type' => $rel['type'], 'target' => $rel['target']];
			}
		}
		return new self($part, $dom, $rels);
	}

	/**
	 * @param string $name the sheet name as the caller wrote it; an exact match wins, then the single one that differs
	 *                     only by case (Excel never holds two such names)
	 * @return array{name:string,part:string} the sheet name as stored and its worksheet part
	 * @throws XlsxRefusal when no sheet has that name, or it is not a worksheet
	 */
	public function sheet(string $name): array {
		$found = null;
		foreach ($this->dom->getElementsByTagNameNS(self::MAIN, 'sheet') as $sheet) {
			if (!$sheet instanceof DOMElement) {
				continue;
			}
			$stored = $sheet->getAttribute('name');
			if ($stored === $name || ($found === null && mb_strtolower($stored) === mb_strtolower($name))) {
				$found = $sheet;
				if ($stored === $name) {
					break;
				}
			}
		}
		if ($found === null) {
			throw new XlsxRefusal(XlsxRefusal::NO_SHEET, $name);
		}
		$rel = $this->rels[$found->getAttributeNS(self::DOC, 'id')] ?? null;
		if ($rel === null) {
			throw new XlsxRefusal(XlsxRefusal::NO_SHEET, $name);
		}
		if (!str_ends_with($rel['type'], '/worksheet')) {
			throw new XlsxRefusal(XlsxRefusal::NOT_WORKSHEET, $found->getAttribute('name'));
		}
		return ['name' => $found->getAttribute('name'), 'part' => $rel['target']];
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
		$root = $this->dom->documentElement ?? throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'workbook');
		$calc = null;
		foreach ($root->childNodes as $child) {
			if ($child instanceof DOMElement && $child->namespaceURI === self::MAIN && $child->localName === 'calcPr') {
				$calc = $child;
			}
		}
		if ($calc === null) {
			$calc = $this->dom->createElementNS(self::MAIN, $root->prefix === '' || $root->prefix === null ? 'calcPr' : $root->prefix . ':calcPr');
			$root->insertBefore($calc, $this->firstAfterCalc($root));
		}
		$calc->setAttribute('fullCalcOnLoad', '1');
		return (string)$this->dom->saveXML();
	}

	/** @param DOMElement $root the workbook element @return DOMElement|null the first child that schema puts after calcPr */
	private function firstAfterCalc(DOMElement $root): ?DOMElement {
		foreach ($root->childNodes as $child) {
			if ($child instanceof DOMElement && in_array($child->localName, self::AFTER_CALC, true)) {
				return $child;
			}
		}
		return null;
	}
}
