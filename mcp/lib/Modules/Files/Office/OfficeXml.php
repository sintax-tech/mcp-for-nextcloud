<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use DOMDocument;
use XMLReader;

/**
 * Safe parsing of one OOXML part: a part with a DTD is refused, no entity is substituted or loaded, nothing is read from
 * the network, and malformed XML is refused instead of being read in part.
 */
final class OfficeXml {
	/** Static parsing only. */
	private function __construct() {
	}

	/**
	 * @param string $xml the part
	 * @return DOMDocument the parsed part
	 * @throws OfficeRefusal for a DTD or malformed XML
	 */
	public static function dom(string $xml): DOMDocument {
		self::refuseDtd($xml);
		$internal = libxml_use_internal_errors(true);
		libxml_clear_errors();
		try {
			$dom = new DOMDocument();
			if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT) || libxml_get_errors() !== []) {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'xml');
			}
			return $dom;
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($internal);
		}
	}

	/**
	 * Streams a part through a callback, for parts too large to hold as a tree (a worksheet).
	 *
	 * @template T
	 * @param string $xml the part
	 * @param callable(XMLReader):T $read reads the whole stream
	 * @return T what the callback answered
	 * @throws OfficeRefusal for a DTD or malformed XML
	 */
	public static function stream(string $xml, callable $read): mixed {
		self::refuseDtd($xml);
		$internal = libxml_use_internal_errors(true);
		libxml_clear_errors();
		$reader = new XMLReader();
		try {
			if (!$reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'xml');
			}
			$result = $read($reader);
			if (libxml_get_errors() !== []) {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'xml');
			}
			return $result;
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors($internal);
		}
	}

	/**
	 * @param string $xml the part
	 * @throws OfficeRefusal when it declares a DTD
	 */
	private static function refuseDtd(string $xml): void {
		if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
			throw new OfficeRefusal(OfficeRefusal::DTD);
		}
	}
}
