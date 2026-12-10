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
	public function testMacroEnabledDocumentKeepsFooterAndMacroBytes(): void {
		$parts = F::docxParts(extra: ['word/footer2.xml' => '<w:ftr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:r><w:t>Footer</w:t></w:r></w:p></w:ftr>', 'word/vbaProject.bin' => 'opaque macro bytes']);
		$parts['[Content_Types].xml'] = F::types(['word/document.xml' => 'application/vnd.ms-word.document.macroEnabled.main+xml', 'word/vbaProject.bin' => 'application/vnd.ms-office.vbaProject']);
		$parts['word/_rels/document.xml.rels'] = F::rels([['rId9', 'styles', 'styles.xml'], ['rId10', 'vbaProject', 'vbaProject.bin']]);
		$result = (new DocxReplacement($this->packages))->build(F::zip($parts), 'Footer', 'Changed', null);
		self::assertTrue($result['macros_preserved']);
		$package = $this->packages->open($result['bytes']);
		try {
			foreach ($parts as $name => $content) {
				if ($name !== 'word/footer2.xml') { self::assertSame($content, $package->part($name), $name); }
			}
			self::assertStringContainsString('Changed', $package->part('word/footer2.xml'));
		}
		finally { $package->close(); }
	}

	/** @return void Refuse Strict stories before returning a candidate, including in mixed packages. */
	public function testStrictStoryPreventsAnyEditPlan(): void {
		$editor = new DocxReplacement($this->packages);
		$parts = F::docxParts(extra: ['word/header1.xml' => '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:r><w:t>Header</w:t></w:r></w:p></w:hdr>']);
		foreach (['word/document.xml', 'word/header1.xml'] as $name) {
			$strict = $parts;
			$strict[$name] = str_replace('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'http://purl.oclc.org/ooxml/wordprocessingml/main', $strict[$name]);
			try { $editor->build(F::zip($strict), 'Olá', 'New', null); self::fail('An edit plan was returned for a Strict story'); }
			catch (ToolFailure $e) { self::assertStringContainsString('ISO Strict DOCX', $e->getMessage()); }
		}
	}

	/** @return void Even relationships unrelated to the chosen story must pass the shared compatibility guard. */
	public function testMarkupCompatibilityInAnUnfollowedRelationshipPreventsThePlan(): void {
		$rels = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" mc:Ignorable="mc"/>';
		$bytes = F::zip(F::docxParts(extra: ['word/_rels/footer9.xml.rels' => $rels]));
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('markup compatibility extensions in package relationships');
		(new DocxReplacement($this->packages))->build($bytes, 'Olá', 'New', null);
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
	/** @return void A Strict settings part can disable tracking, but must still prevent an active tracked edit. */
	public function testStrictRevisionSettingsUseTheNamespacedValue(): void {
		$editor = new DocxReplacement($this->packages);
		$settings = '<w:settings xmlns:w="http://purl.oclc.org/ooxml/wordprocessingml/main"><w:trackRevisions w:val="%s"/></w:settings>';
		$bytes = F::zip(F::docxParts(extra: ['word/settings.xml' => sprintf($settings, 'off')]));
		self::assertIsString($editor->build($bytes, 'Olá', 'New', null)['bytes']);

		$bytes = F::zip(F::docxParts(extra: ['word/settings.xml' => sprintf($settings, 'on')]));
		$this->expectExceptionMessage('tracked changes');
		$editor->build($bytes, 'Olá', 'New', null);
	}
	/** @return void Protected matches are listed separately and never consume an editable number. */
	public function testHyperlinkDoesNotMakeEditableMatchAmbiguous(): void {
		$body = '<w:p><w:hyperlink><w:r><w:t>Acme</w:t></w:r></w:hyperlink><w:r><w:t>Acme</w:t></w:r></w:p>';
		$result = (new DocxReplacement($this->packages))->build(F::zip(F::docxParts($body)), 'Acme', 'New', null);
		self::assertSame(1, $result['count']); self::assertSame(1, $result['occurrence']);
		self::assertCount(1, $result['uneditable_occurrences']);
		self::assertFalse($result['uneditable_occurrences'][0]['editable']);
		$package = $this->packages->open($result['bytes']);
		try { self::assertStringContainsString('<w:t>Acme</w:t>', $package->part('word/document.xml')); self::assertStringContainsString('New', $package->part('word/document.xml')); }
		finally { $package->close(); }
	}

	/** @return void XML 1.0 noncharacters are refused before serializing any candidate. */
	public function testXmlNoncharactersAreRefused(): void {
		foreach (["X\u{FFFE}Y", "X\u{FFFF}Y"] as $replace) {
			try { (new DocxReplacement($this->packages))->build(F::zip(F::docxParts()), 'Olá', $replace, null); self::fail('Invalid XML text accepted'); }
			catch (ToolFailure $e) { self::assertStringContainsString('invalid', $e->getMessage()); }
		}
	}

	/** @return void Revision markup in either a header or footer is refused before any candidate is returned. */
	public function testHeaderAndFooterRevisionsAreRefused(): void {
		foreach (['header1.xml' => 'hdr', 'footer1.xml' => 'ftr'] as $name => $root) {
			$extra = ['word/' . $name => '<w:' . $root . ' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:r><w:rPr><w:rPrChange/></w:rPr><w:t>text</w:t></w:r></w:p></w:' . $root . '>'];
			try { (new DocxReplacement($this->packages))->build(F::zip(F::docxParts(extra: $extra)), 'Olá', 'New', null); self::fail('Header/footer revision accepted'); }
			catch (ToolFailure $e) { self::assertStringContainsString('tracked changes', $e->getMessage()); }
		}
	}

}
