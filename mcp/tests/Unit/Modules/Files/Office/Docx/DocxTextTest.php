<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Docx;
use OCA\Mcp\Modules\Files\Office\Docx\DocxText;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use PHPUnit\Framework\TestCase;
/** DOCX run editing and protected boundaries. */
final class DocxTextTest extends TestCase {
	/** @return void */
	public function testSplitRunsKeepFirstFormattingAndSuffix(): void {
		$part = new DocxText($this->xml('<w:p><w:r><w:rPr><w:b/></w:rPr><w:t>before hel</w:t></w:r><w:r><w:rPr><w:i/></w:rPr><w:t>lo after</w:t></w:r></w:p>'));
		self::assertCount(1, $part->matches('hello'));
		$part->replace('hello', ' & new ', 0);
		$xml = $part->xml();
		self::assertStringContainsString('<w:b/>', $xml);
		self::assertStringContainsString('before  &amp; new ', $xml);
		self::assertStringContainsString(' after', $xml);
	}
	/** @return void */
	public function testEmptyReplacementAndRepeatedMatches(): void {
		$part = new DocxText($this->xml('<w:p><w:r><w:t>same same</w:t></w:r></w:p>'));
		self::assertCount(2, $part->matches('same'));
		$part->replace('same', '', 1);
		self::assertStringContainsString('same ', $part->xml());
	}
	/** @return void */
	public function testProtectedBoundaries(): void {
		foreach (['<w:hyperlink><w:r><w:t>lo</w:t></w:r></w:hyperlink>', '<w:r><w:fldChar w:fldCharType="begin"/><w:instrText>x</w:instrText><w:t>lo</w:t><w:fldChar w:fldCharType="end"/></w:r>', '<w:commentRangeStart w:id="1"/><w:r><w:t>lo</w:t></w:r><w:commentRangeEnd w:id="1"/>', '</w:p><w:p><w:r><w:t>lo</w:t></w:r>'] as $tail) {
			$part = new DocxText($this->xml('<w:p><w:r><w:t>hel</w:t></w:r>' . $tail . '</w:p>'));
			try { $part->matches('hello'); self::fail('Protected match accepted'); } catch (ToolFailure $e) { self::assertStringContainsString('boundary', $e->getMessage()); }
		}
	}
	/** @param string $body body XML @return string document */
	private function xml(string $body): string { return '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body . '</w:body></w:document>'; }
}
