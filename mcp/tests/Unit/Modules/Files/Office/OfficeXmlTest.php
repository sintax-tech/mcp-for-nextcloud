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

	/** A tag up to the tag ceiling reads; one byte more, or an unclosed tag that long, is refused before any parser. */
	public function testTagCeilingIsCountedOnTheBytes(): void {
		$tag = static fn (int $bytes): string => '<r a="' . str_repeat('x', $bytes - strlen('<r a=""/')) . '"/>';
		self::assertSame(OfficeLimits::MAX_TAG_BYTES, strlen($tag(OfficeLimits::MAX_TAG_BYTES)) - 1);
		self::assertSame('r', OfficeXml::dom($tag(OfficeLimits::MAX_TAG_BYTES))->documentElement?->nodeName);
		foreach ([$tag(OfficeLimits::MAX_TAG_BYTES + 1), '<r>' . '<x' . str_repeat(' ', OfficeLimits::MAX_TAG_BYTES)] as $xml) {
			try {
				OfficeXml::stream($xml, static fn (XMLReader $reader): bool => $reader->read());
				self::fail('read');
			} catch (OfficeRefusal $refusal) {
				self::assertSame([OfficeRefusal::TOO_LARGE, 'too_large: tag'], [$refusal->reason, $refusal->getMessage()]);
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
