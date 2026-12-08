<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Docx;
use OCA\Mcp\Modules\Files\Office\Docx\DocxText;
use OCA\Mcp\Modules\Files\Office\Docx\DocxProjection;
use OCA\Mcp\Modules\Files\Office\Docx\DocxPreflight;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Tests\Integration\Files\WordLayoutFixture;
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
		foreach (['</w:p><w:p>', '<w:r><w:br/></w:r>', '<w:r><w:cr/></w:r>', '<w:r><w:tab/></w:r>', '<w:r><w:ptab w:alignment="center" w:relativeTo="margin" w:leader="none"/></w:r>'] as $separator) {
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
		foreach (['moveFrom', 'moveTo', 'ins', 'del', 'rPrChange', 'pPrChange', 'cellIns', 'cellDel', 'cellMerge', 'tblGridChange', 'tblPrExChange', 'moveFromRangeStart', 'moveToRangeStart'] as $name) {
			try { $this->part('<w:p><w:' . $name . '/><w:r><w:t>Text</w:t></w:r></w:p>'); self::fail('Revision accepted'); }
			catch (ToolFailure $e) { self::assertStringContainsString('tracked changes', $e->getMessage()); }
		}
	}
	/** @return iterable<string,array{string}> node families measured in fresh processes */
	public static function memoryScenarios(): iterable {
		foreach (['text', 'cdata', 'comment', 'pi', 'whitespace', 'significant', 'attributes', 'mixed', 'large-compressed', 'large-low-compression', 'large-hybrid', 'large-hybrid-attributes', 'large-media-entities'] as $case) {
			yield $case => [$case];
		}
	}

	/** @param string $case measured node family @return void */
	#[\PHPUnit\Framework\Attributes\DataProvider('memoryScenarios')]
	public function testResidentMemoryAtCeiling(string $case): void {
		foreach (['under' => 'edited', 'over' => 'refused'] as $phase => $expected) {
			$path = tempnam(sys_get_temp_dir(), 'docx-rss-input-');
			self::assertIsString($path);
			try {
				$sizes = DocxMemoryFixture::write($path, $case, $phase === 'over');
				$data = $sizes + self::measureFixture($path);
			} finally {
				unlink($path);
			}
			$output = json_encode($data, JSON_THROW_ON_ERROR);
			self::assertSame($expected, $data['status'], $output);
			self::assertLessThan(128 * 1024 * 1024, $data['rss_bytes'], $output);
			if ($case === 'large-media-entities') {
				$combined = $data['expanded_bytes'] + $data['xml_bytes'];
				$limit = 36 * 1024 * 1024;
				self::assertGreaterThan(7.9 * 1024 * 1024, $data['xml_bytes']);
				self::assertSame(20 * 1024 * 1024 - 16, $data['largest_media_bytes']);
				self::assertLessThan(12 * 1024 * 1024, $data['stored_bytes']);
				self::assertLessThan(32 * 1024 * 1024, $data['expanded_bytes']);
				if ($phase === 'over') {
					self::assertGreaterThan($limit, $combined);
					self::assertLessThan(38 * 1024 * 1024, $combined);
				} else {
					self::assertLessThanOrEqual($limit, $combined);
					self::assertGreaterThan($limit - 16384, $combined);
				}
			} elseif (str_starts_with($case, 'large-')) {
				$hybrid = str_starts_with($case, 'large-hybrid');
				$fitsScannedBytes = $phase === 'under' || $hybrid;
				$scannedLimit = 12 * 1024 * 1024;
				if ($fitsScannedBytes) {
					self::assertGreaterThan(11 * 1024 * 1024, $data['xml_bytes']);
					self::assertLessThan($scannedLimit, $data['xml_bytes']);
				} else {
					self::assertGreaterThan($scannedLimit, $data['xml_bytes']);
				}
				self::assertLessThan(12 * 1024 * 1024, $data['stored_bytes']);
				if ($hybrid) {
					$combined = $data['expanded_bytes'] + $data['xml_bytes'];
					self::assertLessThan(32 * 1024 * 1024, $data['expanded_bytes']);
					if ($phase === 'over') {
						self::assertGreaterThan(DocxPreflight::MAX_COMBINED_BYTES, $combined);
					} else {
						self::assertGreaterThan(DocxPreflight::MAX_COMBINED_BYTES - 1024 * 1024, $combined);
					}
				}
			}
			if (($case === 'mixed' || str_starts_with($case, 'large-hybrid')) && $phase === 'under') {
				self::assertGreaterThan(($case === 'mixed' ? 29 : 23) * 1024 * 1024, $data['expanded_bytes']);
				self::assertGreaterThan(11 * 1024 * 1024, $data['stored_bytes']);
			}
		}
	}

	/** @param string $path prepared DOCX path @return array{status:string,rss_bytes:int,peak_php:int} measurement without fixture allocation */
	private static function measureFixture(string $path): array {
		$command = [PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/DocxMemoryProbe.php', $path];
		$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		self::assertIsResource($process);
		$output = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		self::assertSame(0, proc_close($process), $error);
		return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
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
		DocxProjection::verify('<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>XY</w:t></w:r></w:p></w:body></w:document>', "XmissingY\n");
	}

	/** @return void Word layout declarations, tab stops and drawing text survive story edits. */
	public function testWordLayoutSurvivesAnEdit(): void {
		foreach ([[WordLayoutFixture::document(), 'Jaworski Ltda', 'Shape caption'], [WordLayoutFixture::footer(), 'Confidential', 'w:val="right"']] as [$xml, $find, $preserved]) {
			$part = new DocxText($xml);
			$part->replace($find, 'Updated', 0);
			self::assertStringContainsString($preserved, $part->xml());
		}
	}

	/** @return void Dense non-element nodes must be rejected before DOM allocation. */
	public function testDenseProcessingInstructionsAndCommentsAreRefused(): void {
		foreach (['<?a?>b', '<!---->b'] as $unit) {
			try {
				$this->part(str_repeat($unit, 290000));
				self::fail('Dense non-element nodes bypassed admission');
			} catch (OfficeRefusal $e) {
				self::assertSame('markup', $e->detail);
			}
		}
	}

	/** @return void Protected matches identify the construct instead of reporting an unrelated field. */
	public function testProtectedConstructsHaveDistinctReasons(): void {
		foreach ([
			['<w:sdt><w:sdtContent><w:r><w:t>Acme</w:t></w:r></w:sdtContent></w:sdt>', 'Acme', 'content control'],
			['<w:smartTag><w:r><w:t>Acme</w:t></w:r></w:smartTag>', 'Acme', 'smart tag'],
			['<w:r><w:t>Ac</w:t><w:softHyphen/><w:t>me</w:t></w:r>', 'Acme', 'optional hyphen'],
			['<w:r><w:t>Ac</w:t><w:drawing/><w:t>me</w:t></w:r>', 'Acme', 'drawing'],
			['<mc:AlternateContent xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"><mc:Fallback><w:r><w:pict><v:textbox xmlns:v="urn:schemas-microsoft-com:vml"><w:txbxContent><w:p><w:r><w:t>Acme</w:t></w:r></w:p></w:txbxContent></v:textbox></w:pict></w:r></mc:Fallback></mc:AlternateContent>', 'Acme', 'text box'],
			['<w:customXml><w:r><w:t>Acme</w:t></w:r></w:customXml>', 'Acme', 'custom XML'],
			['<w:dir w:val="rtl"><w:r><w:t>Acme</w:t></w:r></w:dir>', 'Acme', 'text direction'],
		] as [$fragment, $find, $expected]) {
			$match = $this->part('<w:p>' . $fragment . '</w:p>')->matches($find)[0];
			self::assertFalse($match['editable']);
			self::assertStringContainsString($expected, $match['reason']);
		}
	}

	/** @return void Positional tabs never join surrounding words into an editable match. */
	public function testPositionalTabIsAnExplicitSearchBoundary(): void {
		$part = $this->part('<w:p><w:r><w:t>left</w:t><w:ptab/><w:t>right</w:t></w:r></w:p>');
		self::assertSame([], $part->matches('leftright'));
		$this->expectExceptionMessage('positional tabs');
		$part->matches("left\tright");
	}

	/** @return void Nearby identical text highlights the selected occurrence, even next to a tab and UTF-8 text. */
	public function testNearbyOccurrencesHaveDistinctContexts(): void {
		$body = '<w:p><w:r><w:t>À vista</w:t><w:tab/><w:t>Cliente ACME e Cliente ACME até hoje</w:t></w:r></w:p>';
		$matches = $this->part($body)->matches('Cliente ACME');
		self::assertCount(2, $matches);
		self::assertNotSame($matches[0]['context'], $matches[1]['context']);
		self::assertSame('Cliente ACME', $matches[0]['context']['match']);
		self::assertSame("À vista\nCliente ACME e ", $matches[1]['context']['left']);
		self::assertStringContainsString('até hoje', $matches[1]['context']['right']);
	}

	/** @return void Growth in the serialized result also counts toward the scanned XML budget. */
	public function testReplacementCannotGrowPastCombinedXmlBudget(): void {
		$part = $this->part('<w:p><w:r><w:t>Acme</w:t></w:r></w:p>');
		$otherScannedBytes = DocxPreflight::MAX_SCANNED_BYTES - strlen($part->xml()) - 256;
		$this->expectExceptionMessage('Nextcloud editor');
		$part->replace('Acme', str_repeat('x', 500), 0, 0, $otherScannedBytes, $otherScannedBytes);
	}

}
