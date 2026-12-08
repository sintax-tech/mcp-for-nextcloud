<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

use OCA\Mcp\Modules\Files\Office\OfficePackage;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use XMLReader;

/**
 * The ceiling of every part besides the worksheet that an edit reads (the workbook, the relationship parts, the tables):
 * its bytes from the zip directory, then its elements counted by streaming, both before the part is held as a tree or
 * read into memory. A real workbook of any size stays far below; a part built only to exhaust memory is refused.
 */
final class XlsxPartBudget {
	/** Largest workbook, relationship or table part, in bytes. */
	public const MAX_BYTES = 1024 * 1024;
	/** Most elements of a workbook, relationship or table part. */
	public const MAX_ELEMENTS = 20000;

	/** Static checks only. */
	private function __construct() {
	}

	/**
	 * @param OfficePackage $package the open package
	 * @param string $part a part the edit reads; a missing part is left to the reader
	 * @return string|null the part, read once within the ceilings, or null when the package does not hold it
	 * @throws XlsxRefusal when the part passes a ceiling
	 * @throws \OCA\Mcp\Modules\Files\Office\OfficeRefusal when the part is unsafe
	 */
	public static function read(OfficePackage $package, string $part): ?string {
		if (!$package->has($part)) {
			return null;
		}
		foreach ($package->entries() as $entry) {
			if ($entry['name'] === $part && $entry['size'] > self::MAX_BYTES) {
				throw new XlsxRefusal(XlsxRefusal::PART_TOO_LARGE);
			}
		}
		$xml = $package->part($part);
		$within = OfficeXml::stream($xml, static function (XMLReader $reader): bool {
			$elements = 0;
			while ($reader->read()) {
				if ($reader->nodeType === XMLReader::ELEMENT && ++$elements > self::MAX_ELEMENTS) {
					return false;
				}
			}
			return true;
		});
		if (!$within) {
			throw new XlsxRefusal(XlsxRefusal::PART_TOO_LARGE);
		}
		return $xml;
	}

	/**
	 * The relationships of a part, after its relationship part passed the ceilings.
	 *
	 * @param OfficePackage $package the open package
	 * @param string $part source part ('' for the package itself)
	 * @return list<array{id:string,type:string,target:string,external:bool}> its relationships
	 * @throws XlsxRefusal when the relationship part passes a ceiling
	 */
	public static function relationships(OfficePackage $package, string $part): array {
		$dir = $part === '' ? '' : dirname($part);
		self::read($package, ($dir === '' || $dir === '.' ? '' : $dir . '/') . '_rels/' . ($part === '' ? '' : basename($part)) . '.rels');
		return $package->relationships($part);
	}
}
