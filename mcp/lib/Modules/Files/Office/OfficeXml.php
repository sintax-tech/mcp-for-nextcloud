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
 * the network, and malformed XML is refused instead of being read in part. A part with more processing instructions,
 * comments and CDATA sections than {@see OfficeLimits::MAX_MARKUP} is refused on its bytes, before any parser.
 */
final class OfficeXml {
	/** Static parsing only. */
	private function __construct() {
	}

	/**
	 * @param string $xml the part
	 * @return DOMDocument the parsed part
	 * @throws OfficeRefusal for a part that is not UTF-8, a DTD, malformed XML, or more markup than {@see OfficeLimits::MAX_MARKUP}
	 */
	public static function dom(string $xml): DOMDocument {
		self::guard($xml);
		return self::parse($xml, 'dom', null);
	}

	/**
	 * Streams a part through a callback, for parts too large to hold as a tree (a worksheet).
	 *
	 * @template T
	 * @param string $xml the part
	 * @param callable(XMLReader):T $read reads the whole stream
	 * @return T what the callback answered
	 * @throws OfficeRefusal for a part that is not UTF-8, a DTD, malformed XML, or more markup than {@see OfficeLimits::MAX_MARKUP}
	 */
	public static function stream(string $xml, callable $read): mixed {
		self::guard($xml);
		return self::parse($xml, 'stream', $read);
	}

	/**
	 * Parses a part that passed {@see self::guard()}. The parser refuses a document type too, so no entity can expand
	 * even if the bytes ever hid a DTD from the guard: LIBXML_NONET, never NOENT nor DTDLOAD.
	 *
	 * @param string $xml the part
	 * @param string $mode 'dom' for a tree, 'stream' for the callback
	 * @param callable(XMLReader):mixed|null $read the stream callback
	 * @return mixed the tree, or what the callback answered
	 * @throws OfficeRefusal for a document type or malformed XML
	 */
	private static function parse(string $xml, string $mode, ?callable $read): mixed {
		$internal = libxml_use_internal_errors(true);
		libxml_clear_errors();
		$reader = null;
		try {
			if ($mode === 'dom') {
				$dom = new DOMDocument();
				if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT) || libxml_get_errors() !== []) {
					throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'xml');
				}
				if ($dom->doctype !== null) {
					throw new OfficeRefusal(OfficeRefusal::DTD);
				}
				return $dom;
			}
			$reader = new OfficeXmlReader();
			if (!$reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'xml');
			}
			$result = $read === null ? null : $read($reader);
			if (libxml_get_errors() !== []) {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'xml');
			}
			return $result;
		} finally {
			$reader?->close();
			libxml_clear_errors();
			libxml_use_internal_errors($internal);
		}
	}

	/**
	 * The checks every document part passes on its bytes before any parser sees it: UTF-8 first, since the others only
	 * see ASCII markup in UTF-8; then no DTD, no more markup than the ceiling and no tag longer than the ceiling. Used by
	 * {@see self::dom()} and {@see self::stream()}, and by the ODS, ODT and DOCX readers of files_read.
	 *
	 * @param string $xml an XML part
	 * @throws OfficeRefusal ({@see OfficeRefusal::MALFORMED}) for a part that is not UTF-8, ({@see OfficeRefusal::DTD}) for
	 *         a DTD, ({@see OfficeRefusal::TOO_LARGE}) past the markup or the tag ceiling
	 */
	public static function guard(string $xml): void {
		self::refuseEncoding($xml);
		self::scan($xml);
	}

	/**
	 * One pass over the markup, linear in the bytes and without a regular expression. Comments, CDATA sections and
	 * processing instructions are skipped whole and counted against {@see OfficeLimits::MAX_MARKUP}, so DOCTYPE written
	 * inside them is text; a DOCTYPE or ENTITY declaration anywhere else is refused. Every other tag is measured from its
	 * `<` to its `>`, both included, with quoted attribute values (`"` or `'`) skipped, so a `>` inside quotes never
	 * closes it, against {@see OfficeLimits::MAX_TAG_BYTES}. What is not well formed is left to the parser, which
	 * refuses it.
	 *
	 * @param string $xml the part
	 * @throws OfficeRefusal ({@see OfficeRefusal::DTD}) for a DTD, ({@see OfficeRefusal::TOO_LARGE}) past the markup or the
	 *         tag ceiling
	 */
	private static function scan(string $xml): void {
		$markup = 0;
		for ($open = strpos($xml, '<'); $open !== false; $open = strpos($xml, '<', $next)) {
			$end = match (true) {
				substr_compare($xml, '<!--', $open, 4) === 0 => [strpos($xml, '-->', $open + 4), 3],
				substr_compare($xml, '<![CDATA[', $open, 9) === 0 => [strpos($xml, ']]>', $open + 9), 3],
				substr_compare($xml, '<?', $open, 2) === 0 => [strpos($xml, '?>', $open + 2), 2],
				default => null,
			};
			if ($end !== null) {
				if (++$markup > OfficeLimits::MAX_MARKUP) {
					throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'markup');
				}
				if ($end[0] === false) {
					return; // unterminated: the parser refuses it
				}
				$next = $end[0] + $end[1];
				continue;
			}
			if (substr_compare($xml, '<!DOCTYPE', $open, 9, true) === 0 || substr_compare($xml, '<!ENTITY', $open, 8, true) === 0) {
				throw new OfficeRefusal(OfficeRefusal::DTD);
			}
			$next = self::tagEnd($xml, $open);
			if ($next >= strlen($xml)) {
				return;
			}
		}
	}

	/**
	 * @param string $xml the part
	 * @param int $open offset of a tag's `<`
	 * @return int the offset just after its `>`, or the length of the part when it never closes
	 * @throws OfficeRefusal ({@see OfficeRefusal::TOO_LARGE}) when the tag, both delimiters included, is longer than
	 *         {@see OfficeLimits::MAX_TAG_BYTES}, or runs unclosed that far
	 */
	private static function tagEnd(string $xml, int $open): int {
		$length = strlen($xml);
		$at = $open + 1;
		while ($at < $length && $at - $open < OfficeLimits::MAX_TAG_BYTES) {
			$at += strcspn($xml, '>"\'', $at);
			if ($at >= $length || $xml[$at] === '>') {
				break;
			}
			$quote = strpos($xml, $xml[$at], $at + 1); // a quoted value runs to the same quote
			$at = $quote === false ? $length : $quote + 1;
		}
		// $at is the offset of the `>` (or past the end); the tag spans $open..$at, both included.
		if ($at >= $length || $at - $open + 1 > OfficeLimits::MAX_TAG_BYTES) {
			if (min($at, $length) - $open + 1 > OfficeLimits::MAX_TAG_BYTES) {
				throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'tag');
			}
			return $length;
		}
		return $at + 1;
	}

	/**
	 * OOXML parts are UTF-8. A UTF-16 or UTF-32 part (a NUL byte, or a byte-order mark other than UTF-8's), a declaration
	 * of any other encoding, or anything but whitespace before the first `<` is refused: such bytes could hide a DTD or
	 * markup from the checks that follow. Only `<?xml` and whitespace at the very start is the declaration;
	 * `<?xml-stylesheet ...?>` is another processing instruction.
	 *
	 * @param string $xml the part
	 * @throws OfficeRefusal ({@see OfficeRefusal::MALFORMED}) when it is not UTF-8
	 */
	private static function refuseEncoding(string $xml): void {
		$body = str_starts_with($xml, "\xEF\xBB\xBF") ? substr($xml, 3) : $xml;
		if (str_contains($xml, "\0") || !str_starts_with(ltrim($body, " \t\r\n"), '<')
			|| (preg_match('/^<\?xml[ \t\r\n][^?>]*?\bencoding[ \t\r\n]*=[ \t\r\n]*["\']([^"\']*)["\']/', $body, $match) === 1
				&& strcasecmp($match[1], 'UTF-8') !== 0)) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'encoding');
		}
	}
}
