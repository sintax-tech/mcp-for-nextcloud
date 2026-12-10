<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use XMLReader;

/**
 * The kinds of part the readers open through a relationship, and the three things that must agree for each: the whole
 * relationship type URI (transitional or Strict), the content type the package declares for the target
 * part, and the root element of that part. A relationship that points at a part of another kind (a sheet at the styles,
 * a slide at a slide master) is refused as malformed, so it is never read as empty nor as another part's text.
 */
final class OfficePartKind {
	public const WORKSHEET = 'worksheet';
	public const CHARTSHEET = 'chartsheet';
	public const DIALOGSHEET = 'dialogsheet';
	public const SLIDE = 'slide';
	public const NOTES = 'notesSlide';

	/** Relationship type URIs are these bases plus the type name, transitional and Strict (ECMA-376-2 6.5.3.4). */
	private const TYPE_BASES = ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/', 'http://purl.oclc.org/ooxml/officeDocument/relationships/'];

	/** @var array<string,array{0:string,1:string,2:string,3:string}> relationship type name, content type, vocabulary, root */
	private const KINDS = [
		self::WORKSHEET => ['worksheet', 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml', OoxmlNamespaces::SPREADSHEET, 'worksheet'],
		self::CHARTSHEET => ['chartsheet', 'application/vnd.openxmlformats-officedocument.spreadsheetml.chartsheet+xml', OoxmlNamespaces::SPREADSHEET, 'chartsheet'],
		self::DIALOGSHEET => ['dialogsheet', 'application/vnd.openxmlformats-officedocument.spreadsheetml.dialogsheet+xml', OoxmlNamespaces::SPREADSHEET, 'dialogsheet'],
		self::SLIDE => ['slide', 'application/vnd.openxmlformats-officedocument.presentationml.slide+xml', OoxmlNamespaces::PRESENTATION, 'sld'],
		self::NOTES => ['notesSlide', 'application/vnd.openxmlformats-officedocument.presentationml.notesSlide+xml', OoxmlNamespaces::PRESENTATION, 'notes'],
	];

	/** Static checks only. */
	private function __construct() {
	}

	/**
	 * @param array{type:string}|null $rel a relationship
	 * @param list<string> $kinds the kinds it may be
	 * @return string|null the kind its type names, among those; null for none
	 */
	public static function of(?array $rel, array $kinds): ?string {
		foreach ($kinds as $kind) {
			if ($rel !== null && self::isType($rel['type'], self::KINDS[$kind][0])) {
				return $kind;
			}
		}
		return null;
	}

	/**
	 * @param list<array{id:string,type:string,target:string,external:bool}> $rels relationships
	 * @param string $name the relationship type name (officeDocument, sharedStrings), transitional or Strict
	 * @return string|null the internal target of the first one of that type
	 */
	public static function firstTarget(array $rels, string $name): ?string {
		foreach ($rels as $rel) {
			if (!$rel['external'] && self::isType($rel['type'], $name)) {
				return $rel['target'];
			}
		}
		return null;
	}

	/**
	 * @param OfficePackage $package the open package
	 * @param array{type:string,target:string,external:bool}|null $rel the relationship that leads to the part
	 * @param string $kind the kind the part must be
	 * @param string $what what the refusal names (sheet, slide, notes)
	 * @return string the part name, an internal part of that relationship type and content type
	 * @throws OfficeRefusal ({@see OfficeRefusal::MALFORMED}) when the relationship is missing, external, of another type,
	 *         or leads to a part the package lacks or declares with another content type
	 */
	public static function target(OfficePackage $package, ?array $rel, string $kind, string $what): string {
		if ($rel === null || $rel['external'] || self::of($rel, [$kind]) !== $kind || !$package->has($rel['target'])
			|| strcasecmp($package->contentType($rel['target']), self::KINDS[$kind][1]) !== 0) { // media types ignore case (RFC 9110 8.3.1)
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, $what);
		}
		return $rel['target'];
	}

	/**
	 * @param XMLReader $reader on the root element of a part
	 * @param string $kind the kind the part must be
	 * @param string $what what the refusal names
	 * @throws OfficeRefusal ({@see OfficeRefusal::MALFORMED}) when the root is not that kind's, transitional or Strict
	 */
	public static function assertRoot(XMLReader $reader, string $kind, string $what): void {
		[, , $vocabulary, $root] = self::KINDS[$kind];
		if (!OoxmlNamespaces::is((string)$reader->namespaceURI, $vocabulary) || $reader->localName !== $root) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, $what);
		}
	}

	/**
	 * For a part whose content is not used (a chart or dialog sheet): its root is checked and the rest is streamed to the
	 * end, keeping nothing, so malformed XML anywhere in it refuses, within the ceilings of {@see OfficeXml::stream()}.
	 *
	 * @param string $xml the part
	 * @param string $kind the kind it must be
	 * @param string $what what the refusal names
	 * @throws OfficeRefusal when it is unsafe or its root is not that kind's
	 */
	public static function assertPart(string $xml, string $kind, string $what): void {
		OfficeXml::stream($xml, static function (XMLReader $reader) use ($kind, $what): void {
			while ($reader->read() && $reader->nodeType !== XMLReader::ELEMENT) {
			}
			self::assertRoot($reader, $kind, $what);
			while ($reader->read()) {
			}
		});
	}

	/**
	 * @param string $uri a relationship type
	 * @param string $name a type name
	 * @return bool whether the whole URI is that type, transitional or Strict; a URI that only ends with it is not
	 */
	private static function isType(string $uri, string $name): bool {
		foreach (self::TYPE_BASES as $base) {
			if ($uri === $base . $name) {
				return true;
			}
		}
		return false;
	}
}
