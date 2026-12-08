<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Office\OfficeXml;
use XMLReader;

/**
 * The ceilings of a worksheet this editor holds as a tree. libxml allocates the tree outside PHP's memory_limit, so
 * the cost is bounded before the tree is built: the bytes of the part, then its rows, cells and elements, counted by
 * streaming and stopped at the first ceiling passed. Measured with the real resident set size (macOS, PHP 8.5): about
 * 0.5 KiB per row and 0.65 KiB per cell, so a sheet at these ceilings costs about 100 MiB to edit, and the shared
 * strings read for its cells ({@see XlsxCellReading::MAX_SHARED_PART_BYTES}) at most about 21 MiB more: about 128 MiB for
 * the whole edit. A larger sheet is edited in the Nextcloud editor.
 */
final class XlsxSheetSize {
	/** Largest worksheet part, before and after the edit, in bytes. */
	public const MAX_BYTES = 5 * 1024 * 1024;
	/** Most rows of a worksheet. */
	public const MAX_ROWS = 40000;
	/** Most cells of a worksheet. */
	public const MAX_CELLS = 120000;
	/** Most elements of a worksheet, every kind counted (rich text runs and formatting included). */
	public const MAX_ELEMENTS = 320000;

	/** Static checks only. */
	private function __construct() {
	}

	/**
	 * @param string $xml the worksheet part as stored
	 * @param string $name the sheet name, for the refusal
	 * @throws XlsxRefusal when the part passes a ceiling
	 * @throws \OCA\Mcp\Modules\Files\Office\OfficeRefusal when the part is unsafe
	 */
	public static function assertEditable(string $xml, string $name): void {
		self::assertWithin($xml, new XlsxRefusal(XlsxRefusal::SHEET_TOO_LARGE, $name));
	}

	/**
	 * The worksheet the edit would write must stay within the same ceilings, which the receipt and the next edit read it by.
	 *
	 * @param string $xml the worksheet the edit would write
	 * @param string $name the sheet name, for the refusal
	 * @throws XlsxRefusal when it would pass a ceiling
	 */
	public static function assertResult(string $xml, string $name): void {
		try {
			self::assertWithin($xml, new XlsxRefusal(XlsxRefusal::RESULT_TOO_LARGE, $name));
		} catch (\OCA\Mcp\Modules\Files\Office\OfficeRefusal) {
			throw new XlsxRefusal(XlsxRefusal::NOT_FAITHFUL);
		}
	}

	/**
	 * @param string $xml a worksheet
	 * @param XlsxRefusal $refusal what a ceiling passed answers
	 * @throws XlsxRefusal when it passes a ceiling
	 * @throws \OCA\Mcp\Modules\Files\Office\OfficeRefusal when it is unsafe
	 */
	private static function assertWithin(string $xml, XlsxRefusal $refusal): void {
		if (strlen($xml) > self::MAX_BYTES) {
			throw $refusal;
		}
		$within = OfficeXml::stream($xml, static function (XMLReader $reader): bool {
			$rows = $cells = $elements = 0;
			while ($reader->read()) {
				if ($reader->nodeType !== XMLReader::ELEMENT) {
					continue;
				}
				$elements++;
				if ($reader->namespaceURI === XlsxWorkbook::MAIN) {
					$rows += $reader->localName === 'row' ? 1 : 0;
					$cells += $reader->localName === 'c' ? 1 : 0;
				}
				if ($rows > self::MAX_ROWS || $cells > self::MAX_CELLS || $elements > self::MAX_ELEMENTS) {
					return false;
				}
			}
			return true;
		});
		if (!$within) {
			throw $refusal;
		}
	}
}
