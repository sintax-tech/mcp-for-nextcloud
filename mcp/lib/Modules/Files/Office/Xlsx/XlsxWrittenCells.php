<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use DOMElement;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use XMLReader;

/**
 * The guard of every edit, before its plan or its bytes are handed back: the new worksheet is parsed again, by streaming
 * so the tree is not held twice, and each edited cell must read back exactly as asked. Serializing a tree can drop text
 * it cannot write without an error; a difference refuses the edit and nothing is written.
 */
final class XlsxWrittenCells {
	/** Static check only. */
	private function __construct() {
	}

	/**
	 * @param string $xml the new worksheet
	 * @param list<array{0:XlsxCellRef,1:XlsxCellValue}> $cells the cells written and their values
	 * @throws XlsxRefusal when a cell is missing or reads back different
	 */
	public static function assertMatches(string $xml, array $cells): void {
		$expected = [];
		foreach ($cells as [$ref, $value]) {
			$expected[$ref->a1()] = ['kind' => $value->kind, 'value' => $value->display()];
		}
		try {
			$read = OfficeXml::stream($xml, static function (XMLReader $reader) use ($expected): array {
				$found = [];
				while ($reader->read()) {
					if ($reader->nodeType === XMLReader::ELEMENT && $reader->namespaceURI === XlsxWorkbook::MAIN && $reader->localName === 'c'
						&& isset($expected[$ref = strtoupper((string)$reader->getAttribute('r'))])) {
						$node = $reader->expand();
						$found[$ref] = $node instanceof DOMElement ? XlsxCellReading::read($node, []) : null;
					}
				}
				return $found;
			});
		} catch (OfficeRefusal) {
			throw new XlsxRefusal(XlsxRefusal::NOT_FAITHFUL);
		}
		foreach ($expected as $ref => $cell) {
			if (($read[$ref] ?? null) !== $cell) {
				throw new XlsxRefusal(XlsxRefusal::NOT_FAITHFUL, $ref);
			}
		}
	}
}
