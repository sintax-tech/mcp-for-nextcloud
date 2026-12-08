<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office;

use OCA\Mcp\Modules\Files\Office\OfficeLimits;
use OCA\Mcp\Modules\Files\Office\OfficePackage;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

/**
 * The safe OOXML package (OF-0): refusals before anything is read (encrypted, not a zip, unsafe names, zip bomb, too many
 * entries, DTD), what an editor must know (signature, macros, tracked changes), relationships, and the rewrite that
 * replaces only the changed part and keeps every other one byte for byte.
 */
final class OfficePackageTest extends TestCase {
	/** @var list<OfficePackage> packages to close */
	private array $open = [];

	protected function tearDown(): void {
		foreach ($this->open as $package) {
			$package->close();
		}
	}

	/** @return iterable<string,array{string,string}> bytes and the reason they are refused */
	public static function refused(): iterable {
		yield 'encrypted (OLE compound file)' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 504), OfficeRefusal::ENCRYPTED];
		yield 'not a zip' => ['plain text', OfficeRefusal::MALFORMED];
		yield 'parent path' => [OoxmlFixture::zip(['../evil.xml' => '<x/>']), OfficeRefusal::MALFORMED];
		yield 'absolute path' => [OoxmlFixture::zip(['/abs.xml' => '<x/>']), OfficeRefusal::MALFORMED];
		yield 'zip bomb' => [OoxmlFixture::zip(['word/document.xml' => str_repeat('0', 8 * 1024 * 1024)]), OfficeRefusal::TOO_LARGE];
		yield 'too many entries' => [OoxmlFixture::zip(array_fill_keys(array_map(static fn (int $i): string => 'p' . $i . '.xml', range(0, OfficeLimits::MAX_ENTRIES)), '<x/>')), OfficeRefusal::TOO_LARGE];
	}

	/** @param string $bytes the file @param string $reason expected refusal */
	#[\PHPUnit\Framework\Attributes\DataProvider('refused')]
	public function testRefusedBeforeAnyPartIsRead(string $bytes, string $reason): void {
		try {
			$this->open[] = $this->packages()->open($bytes);
			self::fail('opened');
		} catch (OfficeRefusal $refusal) {
			self::assertSame($reason, $refusal->reason);
		}
	}

	/** A part that declares a DTD is never parsed. */
	public function testPartWithADtdIsRefused(): void {
		$parts = OoxmlFixture::docxParts();
		$parts['[Content_Types].xml'] = '<?xml version="1.0"?><!DOCTYPE t [<!ENTITY x SYSTEM "file:///etc/passwd">]><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">&x;</Types>';
		$package = $this->open(OoxmlFixture::zip($parts));
		$this->expectExceptionObject(new OfficeRefusal(OfficeRefusal::DTD));
		$package->contentType('word/document.xml');
	}

	/** Processing instructions, comments and CDATA are counted on the bytes: up to the ceiling a part reads, past it none. */
	public function testMarkupCeilingIsCountedOnTheBytes(): void {
		$within = str_repeat('<!--c-->', OfficeLimits::MAX_MARKUP - 1); // plus the XML declaration
		$parts = OoxmlFixture::docxParts();
		$parts['word/settings.xml'] = '<?xml version="1.0"?><w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">' . $within . '</w:settings>';
		self::assertFalse($this->open(OoxmlFixture::zip($parts))->trackedChanges());
		$parts['word/settings.xml'] = str_replace('<!--c-->', '<?pi?><!--c-->', $parts['word/settings.xml']);
		try {
			$this->open(OoxmlFixture::zip($parts))->trackedChanges();
			self::fail('read');
		} catch (OfficeRefusal $refusal) {
			self::assertSame([OfficeRefusal::TOO_LARGE, 'too_large: markup'], [$refusal->reason, $refusal->getMessage()]);
		}
	}

	/** [Content_Types].xml is read to its end: malformed XML after the matching Override is refused, never half-read. */
	public function testContentTypesAreReadWhole(): void {
		$parts = OoxmlFixture::docxParts();
		$parts['[Content_Types].xml'] = str_replace('</Types>', '<Default Extension="bin" ContentType="x"', $parts['[Content_Types].xml']);
		$package = $this->open(OoxmlFixture::zip($parts));
		try {
			$package->contentType('word/document.xml');
			self::fail('answered from a malformed part');
		} catch (OfficeRefusal $refusal) {
			self::assertSame(OfficeRefusal::MALFORMED, $refusal->reason);
		}
		$clean = $this->open(OoxmlFixture::zip(OoxmlFixture::docxParts()));
		self::assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml', $clean->contentType('word/document.xml'));
		self::assertSame(['word/document.xml' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml'], $clean->contentTypes()['overrides']);
		self::assertSame('application/vnd.openxmlformats-package.relationships+xml', $clean->contentTypes()['defaults']['rels']);
	}

	/** More content types than the package could ever need is refused before they are kept. */
	public function testContentTypesHaveACeiling(): void {
		$parts = OoxmlFixture::docxParts();
		$many = '';
		for ($i = 0; $i <= 2 * OfficeLimits::MAX_ENTRIES; $i++) {
			$many .= '<Default Extension="e' . $i . '" ContentType="x"/>';
		}
		$parts['[Content_Types].xml'] = str_replace('</Types>', $many . '</Types>', $parts['[Content_Types].xml']);
		$this->expectExceptionObject(new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'types'));
		$this->open(OoxmlFixture::zip($parts))->contentType('word/document.xml');
	}

	/** The common API applies markup compatibility to a DOCX relationship part too: ignorable and Fallback, transitional and Strict. */
	public function testDocxRelationshipsApplyMarkupCompatibility(): void {
		$mc = 'xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"';
		$parts = OoxmlFixture::docxParts();
		$rels = $parts['word/_rels/document.xml.rels'];
		preg_match('/<Relationship\b[^>]*\/>/', $rels, $found);
		$parts['word/_rels/document.xml.rels'] = (string)preg_replace('/<Relationships ([^>]*)>.*<\/Relationships>/s',
			'<Relationships $1 ' . $mc . ' xmlns:x="urn:x" mc:Ignorable="x"><x:Extra/><mc:AlternateContent><mc:Choice Requires="x"><x:Other/></mc:Choice>'
			. '<mc:Fallback>' . $found[0] . '</mc:Fallback></mc:AlternateContent></Relationships>', $rels);
		foreach ([OoxmlFixture::zip($parts), OoxmlFixture::strict(OoxmlFixture::zip($parts))] as $bytes) {
			self::assertSame('word/styles.xml', $this->open($bytes)->relationships('word/document.xml')[0]['target'] ?? null);
		}
	}

	/** The common API refuses a Relationship element outside the OPC namespace, in a transitional or a Strict DOCX. */
	public function testForeignRelationshipElementsAreRefused(): void {
		$parts = OoxmlFixture::docxParts();
		$parts['word/_rels/document.xml.rels'] = (string)preg_replace('/<Relationship\b/', '<Relationship xmlns="urn:unknown:relationships"', $parts['word/_rels/document.xml.rels'], 1);
		foreach ([OoxmlFixture::zip($parts), OoxmlFixture::strict(OoxmlFixture::zip($parts))] as $bytes) {
			try {
				$this->open($bytes)->relationships('word/document.xml');
				self::fail('listed');
			} catch (OfficeRefusal $refusal) {
				self::assertSame([OfficeRefusal::MALFORMED, 'malformed: relationships'], [$refusal->reason, $refusal->getMessage()]);
			}
		}
	}

	/** A clean DOCX has no signature, macros or tracked changes; its types and relationships resolve. */
	public function testCleanDocx(): void {
		$package = $this->open(OoxmlFixture::zip(OoxmlFixture::docxParts()));
		self::assertSame([false, false, false], [$package->signed(), $package->macros(), $package->trackedChanges()]);
		self::assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml', $package->contentType('word/document.xml'));
		self::assertSame('application/vnd.openxmlformats-package.relationships+xml', $package->contentType('_rels/.rels'));
		self::assertSame('word/document.xml', $package->relationships('')[0]['target']);
		self::assertSame('word/styles.xml', $package->relationships('word/document.xml')[0]['target']);
	}

	/** @return iterable<string,array{array<string,string>,string,string}> extra parts or body, and what is detected */
	public static function features(): iterable {
		yield 'signature' => [['_xmlsignatures/sig1.xml' => '<Signature/>'], '', 'signed'];
		yield 'macros' => [['word/vbaProject.bin' => 'VBA'], '', 'macros'];
		yield 'track revisions setting' => [['word/settings.xml' => '<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:trackRevisions/></w:settings>'], '', 'trackedChanges'];
		yield 'pending insertion' => [[], '<w:p><w:ins w:id="1" w:author="a"><w:r><w:t>novo</w:t></w:r></w:ins></w:p>', 'trackedChanges'];
		yield 'pending deletion' => [[], '<w:p><w:del w:id="1" w:author="a"><w:r><w:delText>velho</w:delText></w:r></w:del></w:p>', 'trackedChanges'];
		yield 'moved from' => [[], '<w:p><w:moveFrom w:id="1" w:author="a"><w:r><w:t>a</w:t></w:r></w:moveFrom></w:p>', 'trackedChanges'];
		yield 'moved to' => [[], '<w:p><w:moveTo w:id="1" w:author="a"><w:r><w:t>a</w:t></w:r></w:moveTo></w:p>', 'trackedChanges'];
		yield 'run properties change' => [[], '<w:p><w:r><w:rPr><w:b/><w:rPrChange w:id="1" w:author="a"><w:rPr/></w:rPrChange></w:rPr><w:t>a</w:t></w:r></w:p>', 'trackedChanges'];
		yield 'paragraph properties change' => [[], '<w:p><w:pPr><w:jc w:val="center"/><w:pPrChange w:id="1" w:author="a"><w:pPr/></w:pPrChange></w:pPr></w:p>', 'trackedChanges'];
		yield 'section properties change' => [[], '<w:sectPr><w:pgSz w:w="11906"/><w:sectPrChange w:id="1" w:author="a"><w:sectPr/></w:sectPrChange></w:sectPr>', 'trackedChanges'];
		$table = static fn (string $tblPr, string $trPr, string $tcPr): string => '<w:tbl><w:tblPr>' . $tblPr . '</w:tblPr><w:tr><w:trPr>' . $trPr
			. '</w:trPr><w:tc><w:tcPr>' . $tcPr . '</w:tcPr><w:p/></w:tc></w:tr></w:tbl>';
		yield 'table properties change' => [[], $table('<w:tblPrChange w:id="1" w:author="a"><w:tblPr/></w:tblPrChange>', '', ''), 'trackedChanges'];
		yield 'row properties change' => [[], $table('', '<w:trPrChange w:id="1" w:author="a"><w:trPr/></w:trPrChange>', ''), 'trackedChanges'];
		yield 'cell properties change' => [[], $table('', '', '<w:tcPrChange w:id="1" w:author="a"><w:tcPr/></w:tcPrChange>'), 'trackedChanges'];
		$part = static fn (string $root, string $xml): string => '<?xml version="1.0"?><w:' . $root . ' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">' . $xml . '</w:' . $root . '>';
		$ins = '<w:p><w:ins w:id="1" w:author="a"><w:r><w:t>n</w:t></w:r></w:ins></w:p>';
		$del = '<w:p><w:del w:id="1" w:author="a"><w:r><w:delText>v</w:delText></w:r></w:del></w:p>';
		yield 'insertion in a header' => [['word/header1.xml' => $part('hdr', $ins)], '', 'trackedChanges'];
		yield 'deletion in a footer' => [['word/footer2.xml' => $part('ftr', $del)], '', 'trackedChanges'];
		yield 'insertion in a footnote' => [['word/footnotes.xml' => $part('footnotes', '<w:footnote w:id="1">' . $ins . '</w:footnote>')], '', 'trackedChanges'];
		yield 'deletion in an endnote' => [['word/endnotes.xml' => $part('endnotes', '<w:endnote w:id="1">' . $del . '</w:endnote>')], '', 'trackedChanges'];
		yield 'insertion in a comment' => [['word/comments.xml' => $part('comments', '<w:comment w:id="0" w:author="a">' . $ins . '</w:comment>')], '', 'trackedChanges'];
	}

	/** @param array<string,string> $extra parts added @param string $body document body ('' keeps the default) @param string $feature the detector that answers true */
	#[\PHPUnit\Framework\Attributes\DataProvider('features')]
	public function testEditorFeaturesAreDetected(array $extra, string $body, string $feature): void {
		$package = $this->open(OoxmlFixture::zip($body === '' ? OoxmlFixture::docxParts(extra: $extra) : OoxmlFixture::docxParts($body, $extra)));
		self::assertTrue($package->$feature());
	}

	/** w:trackRevisions turned off (false, 0 or off) does not track changes; on, 1, true or no value does. */
	public function testTrackRevisionsHonorsItsValue(): void {
		$settings = static fn (string $attribute): array => ['word/settings.xml' => '<?xml version="1.0"?><w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:trackRevisions' . $attribute . '/></w:settings>'];
		foreach (['false' => false, '0' => false, 'off' => false, 'true' => true, '1' => true, 'on' => true] as $value => $tracked) {
			self::assertSame($tracked, $this->open(OoxmlFixture::zip(OoxmlFixture::docxParts(extra: $settings(' w:val="' . $value . '"'))))->trackedChanges(), (string)$value);
		}
		self::assertTrue($this->open(OoxmlFixture::zip(OoxmlFixture::docxParts(extra: $settings(''))))->trackedChanges(), 'no value');
	}

	/** A pending revision in an ISO Strict DOCX counts like one in a transitional DOCX. */
	public function testStrictDocxRevisionsAreDetected(): void {
		$docx = OoxmlFixture::zip(OoxmlFixture::docxParts('<w:p><w:ins w:id="1" w:author="a"><w:r><w:t>n</w:t></w:r></w:ins></w:p>'));
		self::assertTrue($this->open(OoxmlFixture::strict($docx))->trackedChanges());
		self::assertFalse($this->open(OoxmlFixture::strict(OoxmlFixture::zip(OoxmlFixture::docxParts())))->trackedChanges());
	}

	/** When the first write into the temporary file fails, the file the temp manager made is removed too. */
	public function testAFailedFirstWriteLeavesNoTemporaryFile(): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'ro');
		chmod($path, 0444);
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturn($path);
		try {
			(new OfficePackages($temp))->open(OoxmlFixture::zip(OoxmlFixture::docxParts()));
			self::fail('opened');
		} catch (\RuntimeException $error) {
			self::assertNotInstanceOf(OfficeRefusal::class, $error);
		} finally {
			$left = file_exists($path);
			@chmod($path, 0644);
			@unlink($path);
		}
		self::assertFalse($left, 'the temporary file was left behind');
	}

	/** Revisions only count in text parts, and a clean header, footer or note part is not a pending revision. */
	public function testCleanTextPartsHoldNoRevision(): void {
		$header = '<?xml version="1.0"?><w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:r><w:t>cabeçalho</w:t></w:r></w:p></w:hdr>';
		$package = $this->open(OoxmlFixture::zip(OoxmlFixture::docxParts(extra: ['word/header1.xml' => $header,
			'word/media/ins.xml' => '<w:ins xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>'])));
		self::assertFalse($package->trackedChanges());
	}

	/** The rewrite replaces only the changed part: every other part keeps name, order, bytes, compression and time. */
	public function testRewriteKeepsEveryOtherPartByteForByte(): void {
		$parts = OoxmlFixture::docxParts();
		$original = $this->open(OoxmlFixture::zip($parts, ['word/media/image1.png' => 1]));
		$changed = str_replace('Olá', 'Olá mundo', $parts['word/document.xml']);
		$rewritten = $this->open($this->packages()->rewrite($original, ['word/document.xml' => $changed]));
		self::assertSame(array_column($original->entries(), 'name'), array_column($rewritten->entries(), 'name'));
		self::assertSame(array_column($original->entries(), 'method'), array_column($rewritten->entries(), 'method'));
		self::assertSame(array_column($original->entries(), 'mtime'), array_column($rewritten->entries(), 'mtime'));
		foreach ($original->entries() as $entry) {
			$expected = $entry['name'] === 'word/document.xml' ? $changed : $original->part($entry['name']);
			self::assertSame($expected, $rewritten->part($entry['name']), $entry['name']);
		}
	}

	/** A change to a part the package does not hold is refused, nothing is written. */
	public function testRewriteRefusesAnUnknownPart(): void {
		$this->expectException(OfficeRefusal::class);
		$this->packages()->rewrite($this->open(OoxmlFixture::zip(OoxmlFixture::docxParts())), ['word/new.xml' => '<x/>']);
	}

	/** Closing the package removes its temporary file, once; a refused file leaves none behind either. */
	public function testCloseRemovesTheTemporaryFile(): void {
		$paths = [];
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static function () use (&$paths): string {
			return $paths[] = (string)tempnam(sys_get_temp_dir(), 'off');
		});
		$package = (new OfficePackages($temp))->open(OoxmlFixture::zip(OoxmlFixture::docxParts()));
		self::assertFileExists($paths[0]);
		$package->close();
		$package->close();
		self::assertFileDoesNotExist($paths[0]);
		try {
			(new OfficePackages($temp))->open(OoxmlFixture::zip(['../evil.xml' => '<x/>']));
		} catch (OfficeRefusal) {
		}
		self::assertFileDoesNotExist($paths[1]);
	}

	/** @param string $bytes the file @return OfficePackage the open package, closed after the test */
	private function open(string $bytes): OfficePackage {
		return $this->open[] = $this->packages()->open($bytes);
	}

	/** @return OfficePackages the packages over the system temporary directory */
	private function packages(): OfficePackages {
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'off'));
		return new OfficePackages($temp);
	}
}
