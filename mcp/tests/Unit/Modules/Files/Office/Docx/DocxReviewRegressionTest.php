<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Docx;
use OCA\Mcp\Modules\Files\Office\Docx\DocxText;
use OCA\Mcp\Modules\Files\Office\Docx\DocxPreflight;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use PHPUnit\Framework\TestCase;
/** Word markers, protected occurrences and bounded DOM allocation from review. */
final class DocxReviewRegressionTest extends TestCase {
	/** @param string $body Word body @return DocxText parsed part */
	private function part(string $body): DocxText { return new DocxText('<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body . '</w:body></w:document>'); }
	/** @return void */
	public function testTransparentWordMarkers(): void {
		foreach (['<w:proofErr w:type="spellStart"/>', '<w:bookmarkStart w:id="1" w:name="_GoBack"/><w:bookmarkEnd w:id="1"/>', '<w:permStart w:id="2"/><w:permEnd w:id="2"/>', '<w:lastRenderedPageBreak/>'] as $marker) {
			$part = $this->part('<w:p><w:r><w:t>Jaworski</w:t></w:r>' . $marker . '<w:r><w:t> Ltda</w:t></w:r></w:p>');
			$part->replace('Jaworski Ltda', 'Valor total', 0);
			self::assertStringContainsString($marker, $part->xml());
			self::assertStringContainsString('Valor total', $part->xml());
		}
	}
	/** @return void */
	public function testSeparatorsAndNonOverlappingOccurrences(): void {
		foreach (['</w:p><w:p>', '<w:r><w:br/></w:r>', '<w:r><w:cr/></w:r>', '<w:r><w:tab/></w:r>'] as $separator) {
			$part = $this->part('<w:p><w:r><w:t>d</w:t></w:r>' . $separator . '<w:r><w:t>e</w:t></w:r></w:p>');
			self::assertSame([], $part->matches('de'));
		}
		self::assertSame([], $this->part('<w:tbl><w:tr><w:tc><w:p><w:r><w:t>d</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>e</w:t></w:r></w:p></w:tc></w:tr></w:tbl>')->matches('de'));
		self::assertCount(1, $this->part('<w:p><w:r><w:t>aaa</w:t></w:r></w:p>')->matches('aa'));
	}
	/** @return void */
	public function testProtectedOccurrenceDoesNotHideEditableText(): void {
		$part = $this->part('<w:p><w:r><w:t>Acme </w:t></w:r><w:hyperlink><w:r><w:t>Acme</w:t></w:r></w:hyperlink></w:p>');
		$matches = $part->matches('Acme');
		self::assertTrue($matches[0]['editable']); self::assertFalse($matches[1]['editable']);
		$part->replace('Acme', 'New', 0);
		self::assertStringContainsString('<w:t>Acme</w:t>', $part->xml());
	}
	/** @return void */
	public function testRefuseLargeBeforeDom(): void {
		$this->expectException(ToolFailure::class);
		$this->part('<w:p><w:r><w:t>' . str_repeat('a', 3200000) . '</w:t></w:r></w:p>');
	}
	/** @return void */
	public function testRevisionElementsAreRefusedEverywhere(): void {
		foreach (['moveFrom', 'moveTo', 'ins', 'del', 'rPrChange', 'pPrChange'] as $name) {
			try { $this->part('<w:p><w:' . $name . '/><w:r><w:t>Text</w:t></w:r></w:p>'); self::fail('Revision accepted'); }
			catch (ToolFailure $e) { self::assertStringContainsString('tracked changes', $e->getMessage()); }
		}
	}
	/** @return void Native libxml memory is measured in an isolated PHP process at the admission ceiling. */
	public function testResidentMemoryAtCeiling(): void {
		$process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/DocxMemoryProbe.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		self::assertIsResource($process);
		$output = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
		fclose($pipes[1]); fclose($pipes[2]);
		self::assertSame(0, proc_close($process), $error);
		$data = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
		self::assertSame(3145728, $data['xml_bytes']);
		self::assertLessThan(128 * 1024 * 1024, $data['rss_bytes'], $output);
	}

	/** @return void Element, paragraph, text and nesting ceilings are enforced before allocating DOM. */
	public function testStructuralCeilings(): void {
		foreach ([str_repeat('<w:t/>', 60001), str_repeat('<w:p/>', 60001), str_repeat('<x/>', 300001), str_repeat('<w:r>', 66) . str_repeat('</w:r>', 66)] as $body) {
			try { $this->part($body); self::fail('Oversized structure accepted'); }
			catch (ToolFailure $e) { self::assertStringContainsString('Nextcloud editor', $e->getMessage()); }
		}
	}
	/** @return void The full serialized story must read back exactly, before a candidate can be returned. */
	public function testReadbackMismatchRefusesCandidate(): void {
		$this->expectException(ToolFailure::class);
		DocxPreflight::verifyText('<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>XY</w:t></w:r></w:p></w:body></w:document>', "XmissingY\n");
	}

}
