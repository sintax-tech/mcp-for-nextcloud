<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office;

use OCA\Mcp\Modules\Files\Office\OfficeLimits;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use XMLReader;

/**
 * OOXML parts are UTF-8: a part in UTF-16 or UTF-32, or declaring any other encoding, is refused before the byte checks,
 * which only see ASCII markup in UTF-8. A DTD is refused on the bytes and again by the parser itself, so no entity ever
 * expands, whatever the encoding.
 */
final class OfficeXmlTest extends TestCase {
	private const DTD = '<!DOCTYPE r [<!ENTITY e "EXPANDED">]><r>&e;</r>';

	/** @return iterable<string,array{string}> parts that are not UTF-8 */
	public static function notUtf8(): iterable {
		yield 'UTF-16LE with BOM and DTD' => ["\xFF\xFE" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>' . self::DTD, 'UTF-16LE', 'UTF-8')];
		yield 'UTF-16BE with BOM and DTD' => ["\xFE\xFF" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>' . self::DTD, 'UTF-16BE', 'UTF-8')];
		yield 'UTF-16LE without BOM' => [mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><r>a</r>', 'UTF-16LE', 'UTF-8')];
		yield 'UTF-32LE with BOM' => ["\xFF\xFE\x00\x00" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-32"?><r>a</r>', 'UTF-32LE', 'UTF-8')];
		yield 'declared Latin-1' => ['<?xml version="1.0" encoding="ISO-8859-1"?><r>a</r>'];
		yield 'declared UTF-16 in ASCII bytes' => ['<?xml version="1.0" encoding=\'utf-16\'?><r>a</r>'];
		yield 'something before the markup' => ['Lo' . "\xA7\x94" . '<r>a</r>'];
	}

	/** @param string $xml a part that is not UTF-8 */
	#[DataProvider('notUtf8')]
	public function testPartsThatAreNotUtf8AreRefusedByBothParsers(string $xml): void {
		foreach (['dom' => static fn () => OfficeXml::dom($xml), 'stream' => static fn () => OfficeXml::stream($xml, static fn (XMLReader $r): string => $r->readOuterXml())] as $parser => $parse) {
			try {
				$parse();
				self::fail($parser . ' parsed it');
			} catch (OfficeRefusal $refusal) {
				self::assertSame(OfficeRefusal::MALFORMED, $refusal->reason, $parser);
			}
		}
	}

	/** UTF-8, with or without its BOM, with or without a declaration, still reads. */
	public function testUtf8Reads(): void {
		foreach (['<?xml version="1.0" encoding="UTF-8" standalone="yes"?>', "\xEF\xBB\xBF" . '<?xml version="1.0" encoding="utf-8"?>', '', "\xEF\xBB\xBF", "\n"] as $prolog) {
			self::assertSame('olá', OfficeXml::dom($prolog . '<r>olá</r>')->documentElement?->textContent);
			self::assertSame('olá', OfficeXml::stream($prolog . '<r>olá</r>', static function (XMLReader $reader): string {
				while ($reader->read() && $reader->nodeType !== XMLReader::TEXT) {
				}
				return $reader->value;
			}));
		}
	}

	/**
	 * A tag counts from its `<` to its `>`, both included, and a `>` inside a quoted attribute value does not close it: a
	 * tag of exactly the ceiling reads in both parsers; one byte more, a longer tag with `>` in its quotes, or an unclosed
	 * tag that long is refused before any parser.
	 */
	public function testTagCeilingCountsBothDelimitersAndRespectsQuotes(): void {
		$tag = static fn (int $bytes, string $fill = 'x'): string => '<r a="' . str_repeat($fill, $bytes - strlen('<r a=""/>')) . '"/>';
		self::assertSame(OfficeLimits::MAX_TAG_BYTES, strlen($tag(OfficeLimits::MAX_TAG_BYTES)));
		self::assertSame('r', OfficeXml::dom($tag(OfficeLimits::MAX_TAG_BYTES))->documentElement?->nodeName);
		self::assertTrue(OfficeXml::stream($tag(OfficeLimits::MAX_TAG_BYTES), static fn (XMLReader $reader): bool => $reader->read()));
		self::assertSame('r', OfficeXml::dom("<r b='>'" . substr($tag(OfficeLimits::MAX_TAG_BYTES - 6), 2))->documentElement?->nodeName, 'quotes of both kinds');
		$quoted = '<r a="' . str_repeat('x', 100) . '>' . str_repeat('y', OfficeLimits::MAX_TAG_BYTES) . '"/>';
		foreach (['64 KiB + 1' => $tag(OfficeLimits::MAX_TAG_BYTES + 1), '> in quotes' => $quoted,
			'unclosed' => '<r>' . '<x' . str_repeat(' ', OfficeLimits::MAX_TAG_BYTES)] as $case => $xml) {
			foreach (['dom' => static fn () => OfficeXml::dom($xml), 'stream' => static fn () => OfficeXml::stream($xml, static fn (XMLReader $reader): bool => $reader->read())] as $parser => $parse) {
				try {
					$parse();
					self::fail($case . ': ' . $parser . ' read it');
				} catch (OfficeRefusal $refusal) {
					self::assertSame([OfficeRefusal::TOO_LARGE, 'too_large: tag'], [$refusal->reason, $refusal->getMessage()], $case . ': ' . $parser);
				}
			}
		}
	}

	/** DOCTYPE written as text in a comment or a CDATA section is text, not a DTD; a stylesheet PI is not the declaration. */
	public function testDoctypeAsTextAndStylesheetPisRead(): void {
		foreach (['<r><!-- <!DOCTYPE x [<!ENTITY e "y">]> --></r>', '<r><![CDATA[<!DOCTYPE x> <!ENTITY e "y">]]></r>',
			'<?xml version="1.0" encoding="UTF-8"?><?xml-stylesheet type="text/xsl" href="a.xsl"?><r/>',
			'<?xml-stylesheet type="text/xsl" href="a.xsl" encoding="ISO-8859-1"?><r/>'] as $xml) {
			self::assertSame('r', OfficeXml::dom($xml)->documentElement?->nodeName, $xml);
			self::assertTrue(OfficeXml::stream($xml, static fn (XMLReader $reader): bool => $reader->read()), $xml);
		}
		foreach (['<?xml version="1.0"?><!DOCTYPE r><r/>', '<!-- c --><!DOCTYPE r [<!ENTITY e "y">]><r>&e;</r>'] as $xml) {
			try {
				OfficeXml::dom($xml);
				self::fail('read ' . $xml);
			} catch (OfficeRefusal $refusal) {
				self::assertSame(OfficeRefusal::DTD, $refusal->reason, $xml);
			}
		}
	}

	/** A DTD is refused before parsing and, if the bytes ever hid it, by the parser: a document type node is never read. */
	public function testADocumentTypeNodeIsRefusedByTheParsersToo(): void {
		$guarded = new \ReflectionMethod(OfficeXml::class, 'parse');
		foreach (['dom', 'stream'] as $mode) {
			try {
				$guarded->invoke(null, '<?xml version="1.0"?>' . self::DTD, $mode, static function (XMLReader $reader): void {
					while ($reader->read()) {
					}
				});
				self::fail($mode . ' read a document type');
			} catch (OfficeRefusal $refusal) {
				self::assertSame(OfficeRefusal::DTD, $refusal->reason, $mode);
			}
		}
	}
}
