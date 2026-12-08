<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Docx;
use OCA\Mcp\Modules\Files\Office\Docx\DocxReplacement;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture as F;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;
/** Real ZIP edits preserve every unrelated part and require an unambiguous explicit choice. */
final class DocxReplacementTest extends TestCase {
	private OfficePackages $packages;
	/** @return void */
	protected function setUp(): void {
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'docx-test-'));
		$this->packages = new OfficePackages($temp);
	}
	/** @return void */
	public function testAmbiguityAndHeaderChoicePreserveOtherParts(): void {
		$parts = F::docxParts('<w:tbl><w:tr><w:tc><w:p><w:r><w:t>same</w:t></w:r></w:p></w:tc></w:tr></w:tbl>', ['word/header1.xml' => '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:r><w:t>same</w:t></w:r></w:p></w:hdr>']);
		$editor = new DocxReplacement($this->packages);
		$bytes = F::zip($parts);
		$plan = $editor->build($bytes, 'same', 'new & text', null);
		self::assertTrue($plan['requires_occurrence']); self::assertNull($plan['bytes']); self::assertSame(2, $plan['count']);
		$changed = $editor->build($bytes, 'same', 'new & text', 2);
		$package = $this->packages->open($changed['bytes']);
		try {
			foreach ($parts as $name => $xml) {
				if ($name !== 'word/header1.xml') { self::assertSame($xml, $package->part($name), $name); }
			}
			self::assertStringContainsString('new &amp; text', $package->part('word/header1.xml'));
		} finally { $package->close(); }
	}
	/** @return void */
	public function testFooterAndMacroBytesSurvive(): void {
		$parts = F::docxParts(extra: ['word/footer2.xml' => '<w:ftr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:r><w:t>Footer</w:t></w:r></w:p></w:ftr>', 'word/vbaProject.bin' => 'opaque macro bytes']);
		$result = (new DocxReplacement($this->packages))->build(F::zip($parts), 'Footer', 'Changed', null);
		self::assertTrue($result['macros_preserved']);
		$package = $this->packages->open($result['bytes']);
		try { self::assertSame('opaque macro bytes', $package->part('word/vbaProject.bin')); self::assertStringContainsString('Changed', $package->part('word/footer2.xml')); }
		finally { $package->close(); }
	}
	/** @return void */
	public function testMatchLimitAndOccurrenceRange(): void {
		foreach ([['x', null, str_repeat('x ', 101)], ['x', 2, 'x']] as [$find, $occurrence, $text]) {
			try { (new DocxReplacement($this->packages))->build(F::zip(F::docxParts('<w:p><w:r><w:t>' . $text . '</w:t></w:r></w:p>')), $find, 'a', $occurrence); self::fail('Unbounded or invalid choice accepted'); }
			catch (ToolFailure $e) { self::assertNotEmpty($e->getMessage()); }
		}
	}

	/** @return void */
	public function testEmptyFindAndEncryptedRefusals(): void {
		foreach (['', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"] as $bytes) {
			try { (new DocxReplacement($this->packages))->build($bytes, 'x', '', null); self::fail('Invalid package accepted'); } catch (ToolFailure $e) { self::assertNotEmpty($e->getMessage()); }
		}
		$this->expectException(ToolFailure::class);
		(new DocxReplacement($this->packages))->build(F::zip(F::docxParts()), '', '', null);
	}
	/** @return void */
	public function testNeutralizationAndDeletion(): void {
		$editor = new DocxReplacement($this->packages);
		$bytes = F::zip(F::docxParts());
		self::assertSame('safe', $editor->build($bytes, 'Olá', "s\u{202E}afe\x01", null)['after']);
		self::assertSame('', $editor->build($bytes, 'Olá', '', null)['after']);
	}
	/** @return void */
	public function testSignedAndTrackedChangesAreRefused(): void {
		foreach ([['_xmlsignatures/sig1.xml' => '<Signature/>'], ['word/settings.xml' => '<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:trackRevisions/></w:settings>']] as $extra) {
			try { (new DocxReplacement($this->packages))->build(F::zip(F::docxParts(extra: $extra)), 'Olá', 'x', null); self::fail('Unsafe edit accepted'); } catch (ToolFailure $e) { self::assertStringContainsString('Signed', $e->getMessage()); }
		}
	}
}
