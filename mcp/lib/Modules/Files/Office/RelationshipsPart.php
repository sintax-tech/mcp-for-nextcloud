<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use XMLReader;

/**
 * One OPC relationships part (`_rels/*.rels`): an OPC Relationships root holding only OPC Relationship elements.
 * Markup compatibility (ECMA-376 Part 3) is not supported here: a part with any MCE attribute (mc:Ignorable,
 * mc:ProcessContent, mc:MustUnderstand, or any other) or element (mc:AlternateContent, mc:Choice, mc:Fallback) is refused
 * as malformed with the detail {@see OfficeRefusal::COMPATIBILITY}, never read as an empty or partial list. Real Office,
 * LibreOffice, Google and Strict packages do not use it there. Comments and whitespace are not MCE and are read past.
 */
final class RelationshipsPart {
	/** Namespace of OPC relationship parts, the same in transitional and Strict packages. */
	public const NS = 'http://schemas.openxmlformats.org/package/2006/relationships';
	private const MCE = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

	/** Static reading only. */
	private function __construct() {
	}

	/**
	 * @param string $xml the relationships part
	 * @param string $base directory of the source part, '' for the package itself
	 * @return list<array{id:string,type:string,target:string,external:bool}> its relationships, in document order, with
	 *                                                                         internal targets resolved to part names
	 * @throws OfficeRefusal when the part is unsafe, uses markup compatibility (detail {@see OfficeRefusal::COMPATIBILITY}),
	 *         holds anything but OPC Relationship elements, has a target outside the package ({@see OfficeRefusal::MALFORMED}),
	 *         or holds more than {@see OfficeLimits::MAX_RELATIONSHIPS}
	 */
	public static function read(string $xml, string $base): array {
		return OfficeXml::stream($xml, static function (XMLReader $reader) use ($base): array {
			$out = [];
			while ($reader->read()) {
				if ($reader->nodeType !== XMLReader::ELEMENT) {
					continue;
				}
				self::refuseCompatibility($reader);
				$expected = $reader->depth === 0 ? 'Relationships' : 'Relationship';
				if ($reader->namespaceURI !== self::NS || $reader->localName !== $expected || $reader->depth > 1) {
					throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'relationships');
				}
				if ($reader->depth === 0) {
					continue;
				}
				if (count($out) >= OfficeLimits::MAX_RELATIONSHIPS) { // refused before one more is kept
					throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'relationships');
				}
				$external = $reader->getAttribute('TargetMode') === 'External';
				$target = (string)$reader->getAttribute('Target');
				$out[] = ['id' => (string)$reader->getAttribute('Id'), 'type' => (string)$reader->getAttribute('Type'), 'external' => $external,
					'target' => $external ? $target : self::resolve($base, $target)];
			}
			return $out;
		});
	}

	/**
	 * @param XMLReader $reader on an element
	 * @throws OfficeRefusal ({@see OfficeRefusal::MALFORMED}, detail {@see OfficeRefusal::COMPATIBILITY}) when the element
	 *         or any of its attributes is in the markup compatibility namespace
	 */
	private static function refuseCompatibility(XMLReader $reader): void {
		$found = $reader->namespaceURI === self::MCE;
		if ($reader->hasAttributes && $reader->moveToFirstAttribute()) {
			do {
				$found = $found || $reader->namespaceURI === self::MCE;
			} while ($reader->moveToNextAttribute());
			$reader->moveToElement();
		}
		if ($found) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, OfficeRefusal::COMPATIBILITY);
		}
	}

	/**
	 * @param string $dir directory of the source part, '' for the root
	 * @param string $target relationship target, relative or absolute within the package
	 * @return string the part name
	 * @throws OfficeRefusal when the target leaves the package
	 */
	private static function resolve(string $dir, string $target): string {
		$path = str_starts_with($target, '/') ? ltrim($target, '/') : ($dir === '' ? $target : $dir . '/' . $target);
		$parts = [];
		foreach (explode('/', $path) as $segment) {
			if ($segment === '' || $segment === '.') {
				continue;
			}
			if ($segment === '..') {
				if ($parts === []) {
					throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'target');
				}
				array_pop($parts);
				continue;
			}
			$parts[] = $segment;
		}
		return implode('/', $parts);
	}
}
