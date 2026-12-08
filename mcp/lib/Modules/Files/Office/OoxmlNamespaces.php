<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use XMLReader;

/**
 * The two namespace sets an OOXML part may use: the transitional one Office writes by default and the ISO Strict one
 * (purl.oclc.org) it writes on request. Readers accept both, and refuse a part whose root element is in neither, so an
 * unknown variant is reported instead of reading as an empty document.
 */
final class OoxmlNamespaces {
	public const SPREADSHEET = 'spreadsheetml';
	public const PRESENTATION = 'presentationml';
	public const DRAWING = 'drawingml';
	public const WORD = 'wordprocessingml';

	/** @var array<string,list<string>> transitional and Strict namespace of each vocabulary */
	private const URIS = [
		self::SPREADSHEET => ['http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'http://purl.oclc.org/ooxml/spreadsheetml/main'],
		self::PRESENTATION => ['http://schemas.openxmlformats.org/presentationml/2006/main', 'http://purl.oclc.org/ooxml/presentationml/main'],
		self::DRAWING => ['http://schemas.openxmlformats.org/drawingml/2006/main', 'http://purl.oclc.org/ooxml/drawingml/main'],
		self::WORD => ['http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'http://purl.oclc.org/ooxml/wordprocessingml/main'],
	];

	/** Namespaces of the r:id attribute that points at a relationship, transitional and Strict. */
	private const RELATIONSHIPS = ['http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'http://purl.oclc.org/ooxml/officeDocument/relationships'];

	/** Static checks only. */
	private function __construct() {
	}

	/**
	 * @param string $uri a namespace URI
	 * @param string $vocabulary one of the constants of this class
	 * @return bool whether it is that vocabulary, transitional or Strict
	 */
	public static function is(string $uri, string $vocabulary): bool {
		return in_array($uri, self::URIS[$vocabulary], true);
	}

	/**
	 * @param string $uri a namespace URI
	 * @param string $vocabulary one of the constants of this class
	 * @return bool whether it is that vocabulary's ISO Strict namespace
	 */
	public static function isStrict(string $uri, string $vocabulary): bool {
		return $uri === self::URIS[$vocabulary][1];
	}

	/**
	 * @param XMLReader $reader on an element
	 * @return string its r:id, transitional or Strict; '' when it has none
	 */
	public static function relationshipId(XMLReader $reader): string {
		foreach (self::RELATIONSHIPS as $uri) {
			$id = $reader->getAttributeNs('id', $uri);
			if ($id !== null) {
				return $id;
			}
		}
		return '';
	}

	/**
	 * @param XMLReader $reader on the root element of a part
	 * @param string $vocabulary the vocabulary the part must be in
	 * @throws OfficeRefusal ({@see OfficeRefusal::MALFORMED}) when the root is in neither of its namespaces
	 */
	public static function assertRoot(XMLReader $reader, string $vocabulary): void {
		if (!self::is((string)$reader->namespaceURI, $vocabulary)) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'namespace');
		}
	}
}
