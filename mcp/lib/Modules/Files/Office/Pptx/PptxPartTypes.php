<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Pptx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;
use XMLReader;

/** Rejects ambiguous declarations before the shared Office MIME lookup picks its first declaration. */
final class PptxPartTypes {
	private const NAMESPACE = 'http://schemas.openxmlformats.org/package/2006/content-types';

	private function __construct() {}

	/** @param string $xml preflighted content types manifest @param list<string> $parts ZIP member names */
	public static function assertUnambiguous(string $xml, array $parts): void {
		$names = array_fill_keys(array_map('strtolower', $parts), true);
		$extensions = array_fill_keys(array_map(
			static fn (string $part): string => strtolower(pathinfo($part, PATHINFO_EXTENSION)),
			$parts,
		), true);

		OfficeXml::stream($xml, static function (XMLReader $reader) use ($names, $extensions): void {
			$seen = [];
			while ($reader->read()) {
				if ($reader->nodeType !== XMLReader::ELEMENT || $reader->namespaceURI !== self::NAMESPACE
					|| !in_array($reader->localName, ['Override', 'Default'], true)) {
					continue;
				}
				$isOverride = $reader->localName === 'Override';
				$key = $isOverride
					? strtolower(ltrim((string)$reader->getAttribute('PartName'), '/'))
					: strtolower((string)$reader->getAttribute('Extension'));
				if (!isset(($isOverride ? $names : $extensions)[$key])) {
					continue;
				}
				$identity = $reader->localName . ':' . $key;
				if ($reader->depth !== 1 || isset($seen[$identity])) {
					throw new ToolFailure(OfficePptxMessages::unexpectedStructure());
				}
				$seen[$identity] = true;
			}
		});
	}
}
