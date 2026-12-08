<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office;

use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Extraction\ToolTextContent;
use OCA\Mcp\Platform\Php\MemoryLimit;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A sheet or a slide is read only from a part of its own kind: the relationship type, the content type of the target
 * part and its root element must all agree (worksheet, slide, notes slide), in transitional and Strict packages. A part
 * of another kind is refused as extraction_failed, never read as empty or as someone else's text. Chart sheets and
 * dialog sheets, which hold no cells, are listed by name with their type and no range; any other sheet kind is refused.
 */
final class OfficePartTypesTest extends TestCase {
	private const WORKSHEET = 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml';
	private const SLIDE = 'application/vnd.openxmlformats-officedocument.presentationml.slide+xml';

	/** @return iterable<string,array{string}> how a sheet or slide is made to point at the wrong kind of part */
	public static function mismatches(): iterable {
		foreach (['xlsx: target is another existing part', 'xlsx: relationship type changed', 'xlsx: content type changed', 'xlsx: root changed',
			'pptx: target is the notes part', 'pptx: relationship type changed', 'pptx: content type changed', 'pptx: root changed',
			'pptx: notes relationship points at a slide'] as $case) {
			yield $case => [$case];
		}
	}

	/** @param string $case the mismatch */
	#[DataProvider('mismatches')]
	public function testAPartOfTheWrongKindIsRefused(string $case): void {
		foreach (['transitional' => static fn (string $b): string => $b, 'Strict' => static fn (string $b): string => OoxmlFixture::strict($b)] as $variant => $make) {
			[$bytes, $name] = self::mismatch($case);
			$result = $this->tool($make($bytes), $name);
			self::assertSame(['', 'extraction_failed'], [$result['text'], $result['lossless_reason'] ?? null], $variant . ' ' . $case);
		}
	}

	/**
	 * Part names (ECMA-376-2 7.2.3.5) and media types (RFC 9110 8.3.1) compare without regard to case: an Override whose
	 * PartName or ContentType differs only in case still declares the part, and still takes precedence over a Default.
	 */
	public function testPartNamesAndContentTypesIgnoreCase(): void {
		$xlsx = OoxmlFixture::xlsx(['S' => '<row r="1"><c r="A1" t="inlineStr"><is><t>a</t></is></c></row>']);
		$pptx = OoxmlFixture::pptx([[OoxmlFixture::shape('', 'slide'), null]]);
		$types = static fn (string $part, string $type, string $default = ''): string => OoxmlFixture::types(
			['xl/workbook.xml' => OoxmlFixture::XLSX . '.main+xml', 'ppt/presentation.xml' => OoxmlFixture::PPTX . '.main+xml', $part => $type], $default);
		$reads = [
			'part name case' => [$xlsx, 'x.xlsx', $types('XL/Worksheets/SHEET1.xml', self::WORKSHEET)],
			'content type case' => [$xlsx, 'x.xlsx', $types('xl/worksheets/sheet1.xml', strtoupper(self::WORKSHEET))],
			'both, in a presentation' => [$pptx, 'x.pptx', $types('PPT/Slides/Slide1.XML', 'Application/Vnd.OpenXmlFormats-OfficeDocument.PresentationML.Slide+XML')],
		];
		foreach ($reads as $case => [$bytes, $name, $declared]) {
			foreach (['transitional' => $bytes, 'Strict' => OoxmlFixture::strict($bytes)] as $variant => $package) {
				$result = $this->tool(OoxmlFixture::replace($package, ['[Content_Types].xml' => $declared]), $name);
				self::assertNotSame('', $result['text'], $variant . ' ' . $case);
				self::assertSame('document_extraction', $result['lossless_reason'] ?? null, $variant . ' ' . $case);
			}
		}
		$override = $types('XL/WORKSHEETS/sheet1.xml', 'application/xml', '<Default Extension="XML" ContentType="' . self::WORKSHEET . '"/>');
		self::assertSame('extraction_failed', $this->tool(OoxmlFixture::replace($xlsx, ['[Content_Types].xml' => $override]), 'x.xlsx')['lossless_reason'] ?? null, 'the Override wins over the Default');
	}

	/**
	 * A relationship type is the whole URI (ECMA-376-2 6.5.3.4): one that only ends like a known type, such as
	 * http://example.com/x/worksheet, names no known part, so the sheet, slide, notes or main part it leads to is refused.
	 */
	public function testRelationshipTypesCompareWholeUris(): void {
		$xlsx = OoxmlFixture::xlsx(['S' => '<row r="1"><c r="A1" t="inlineStr"><is><t>a</t></is></c></row>']);
		$pptx = OoxmlFixture::pptx([[OoxmlFixture::shape('', 'slide'), OoxmlFixture::shape('body', 'nota')]]);
		$retype = static fn (string $rels, string $type): string => (string)preg_replace('#Type="[^"]*/' . $type . '"#', 'Type="http://example.com/x/' . $type . '"', $rels);
		$cases = ['worksheet' => [$xlsx, 'xl/_rels/workbook.xml.rels', 'worksheet', 'x.xlsx'], 'slide' => [$pptx, 'ppt/_rels/presentation.xml.rels', 'slide', 'x.pptx'],
			'notes slide' => [$pptx, 'ppt/slides/_rels/slide1.xml.rels', 'notesSlide', 'x.pptx'], 'main part' => [$xlsx, '_rels/.rels', 'officeDocument', 'y.xlsx']];
		foreach ($cases as $case => [$bytes, $part, $type, $name]) {
			foreach (['transitional' => $bytes, 'Strict' => OoxmlFixture::strict($bytes)] as $variant => $package) {
				$rels = $retype(self::read($package, $part), $type);
				self::assertStringContainsString('http://example.com/x/' . $type, $rels, $case);
				$result = $this->tool(OoxmlFixture::replace($package, [$part => $rels]), $name);
				$case === 'notes slide'
					? self::assertSame("## Slide 1\nslide", $result['text'], $variant . ' ' . $case . ': an unknown relationship is not the notes')
					: self::assertSame(['', 'extraction_failed'], [$result['text'], $result['lossless_reason'] ?? null], $variant . ' ' . $case);
			}
		}
	}

	/** @param string $bytes a package @param string $name a part @return string that part */
	private static function read(string $bytes, string $name): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'pt');
		file_put_contents($path, $bytes);
		$zip = new \ZipArchive();
		$zip->open($path);
		$content = (string)$zip->getFromName($name);
		$zip->close();
		unlink($path);
		return $content;
	}

	/** Chart and dialog sheets are listed with their type and no cells; worksheets keep their text; a macro sheet is refused. */
	public function testChartAndDialogSheetsAreListedExplicitly(): void {
		$xlsx = OoxmlFixture::xlsx(['Dados' => '<row r="1"><c r="A1" t="inlineStr"><is><t>valor</t></is></c></row>']);
		$ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="' . OoxmlFixture::REL . '"';
		$book = '<?xml version="1.0"?><workbook ' . $ns . '><sheets><sheet name="Dados" sheetId="1" r:id="rId1"/><sheet name="Gráfico" sheetId="2" r:id="rIdC"/>'
			. '<sheet name="Diálogo" sheetId="3" r:id="rIdD"/></sheets></workbook>';
		$rels = OoxmlFixture::rels([['rIdS', 'sharedStrings', 'sharedStrings.xml'], ['rId1', 'worksheet', 'worksheets/sheet1.xml'],
			['rIdC', 'chartsheet', 'chartsheets/sheet1.xml'], ['rIdD', 'dialogsheet', 'dialogsheets/sheet1.xml']]);
		$types = OoxmlFixture::types(['xl/workbook.xml' => OoxmlFixture::XLSX . '.main+xml', 'xl/worksheets/sheet1.xml' => self::WORKSHEET,
			'xl/sharedStrings.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml',
			'xl/chartsheets/sheet1.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.chartsheet+xml',
			'xl/dialogsheets/sheet1.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.dialogsheet+xml']);
		$bytes = OoxmlFixture::replace($xlsx, ['[Content_Types].xml' => $types, 'xl/workbook.xml' => $book, 'xl/_rels/workbook.xml.rels' => $rels,
			'xl/chartsheets/sheet1.xml' => '<?xml version="1.0"?><chartsheet ' . $ns . '><drawing r:id="rId1"/></chartsheet>',
			'xl/dialogsheets/sheet1.xml' => '<?xml version="1.0"?><dialogsheet ' . $ns . '/>']);
		foreach (['transitional' => $bytes, 'Strict' => OoxmlFixture::strict($bytes)] as $variant => $package) {
			$result = $this->tool($package, 'c.xlsx');
			self::assertSame("## Dados\nvalor\n\n## Gráfico\n\n## Diálogo", $result['text'], $variant);
			self::assertSame([['name' => 'Dados', 'range' => 'A1:A1', 'type' => 'worksheet'], ['name' => 'Gráfico', 'range' => null, 'type' => 'chartsheet'],
				['name' => 'Diálogo', 'range' => null, 'type' => 'dialogsheet']], $result['sheets'], $variant);
		}
		$macro = OoxmlFixture::replace($xlsx, ['xl/_rels/workbook.xml.rels' => str_replace('/worksheet"', '/xlMacrosheet"', OoxmlFixture::rels([['rIdS', 'sharedStrings', 'sharedStrings.xml'], ['rId1', 'worksheet', 'worksheets/sheet1.xml']]))]);
		self::assertSame('extraction_failed', $this->tool($macro, 'm.xlsx')['lossless_reason'] ?? null);
	}

	/** A chart or dialog sheet is read to its end, keeping nothing: malformed XML far after its root is refused, not listed. */
	public function testMalformedChartAndDialogSheetsAreRefused(): void {
		$xlsx = OoxmlFixture::xlsx(['Dados' => '<row r="1"><c r="A1" t="inlineStr"><is><t>valor</t></is></c></row>']);
		$ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="' . OoxmlFixture::REL . '"';
		foreach (['chartsheet', 'dialogsheet'] as $kind) {
			$book = '<?xml version="1.0"?><workbook ' . $ns . '><sheets><sheet name="Aba" sheetId="1" r:id="rIdX"/></sheets></workbook>';
			$rels = OoxmlFixture::rels([['rIdX', $kind, $kind . 's/sheet1.xml']]);
			$types = OoxmlFixture::types(['xl/workbook.xml' => OoxmlFixture::XLSX . '.main+xml',
				'xl/' . $kind . 's/sheet1.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.' . $kind . '+xml']);
			$far = str_repeat('<sheetPr codeName="' . str_repeat('x', 200) . '"/>', 1500); // the error comes well after the root
			foreach (['<' . $kind . ' ' . $ns . '>' . $far . '<unclosed></' . $kind . '>', '<' . $kind . ' ' . $ns . '>' . $far . '<a></b></' . $kind . '>'] as $broken) {
				$bytes = OoxmlFixture::replace($xlsx, ['[Content_Types].xml' => $types, 'xl/workbook.xml' => $book, 'xl/_rels/workbook.xml.rels' => $rels,
					'xl/' . $kind . 's/sheet1.xml' => '<?xml version="1.0"?>' . $broken]);
				foreach (['transitional' => $bytes, 'Strict' => OoxmlFixture::strict($bytes)] as $variant => $package) {
					$result = $this->tool($package, 'b.xlsx');
					self::assertSame(['', 'extraction_failed'], [$result['text'], $result['lossless_reason'] ?? null], $variant . ' ' . $kind);
				}
			}
		}
	}

	/**
	 * @param string $case the mismatch
	 * @return array{0:string,1:string} the package and its file name
	 */
	private static function mismatch(string $case): array {
		$xlsx = OoxmlFixture::xlsx(['S' => '<row r="1"><c r="A1" t="inlineStr"><is><t>a</t></is></c></row>'], ['<t>b</t>']);
		$xlsxRels = [['rIdS', 'sharedStrings', 'sharedStrings.xml'], ['rId1', 'worksheet', 'worksheets/sheet1.xml']];
		$pptx = OoxmlFixture::pptx([[OoxmlFixture::shape('', 'slide'), OoxmlFixture::shape('body', 'nota')]]);
		$p = 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"';
		return match ($case) {
			'xlsx: target is another existing part' => [OoxmlFixture::replace($xlsx, ['xl/_rels/workbook.xml.rels' => OoxmlFixture::rels([$xlsxRels[0], ['rId1', 'worksheet', 'sharedStrings.xml']])]), 'x.xlsx'],
			'xlsx: relationship type changed' => [OoxmlFixture::replace($xlsx, ['xl/_rels/workbook.xml.rels' => OoxmlFixture::rels([$xlsxRels[0], ['rId1', 'styles', 'worksheets/sheet1.xml']])]), 'x.xlsx'],
			'xlsx: content type changed' => [OoxmlFixture::replace($xlsx, ['[Content_Types].xml' => OoxmlFixture::types(['xl/workbook.xml' => OoxmlFixture::XLSX . '.main+xml',
				'xl/worksheets/sheet1.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml'])]), 'x.xlsx'],
			'xlsx: root changed' => [OoxmlFixture::replace($xlsx, ['xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>']), 'x.xlsx'],
			'pptx: target is the notes part' => [OoxmlFixture::replace($pptx, ['ppt/_rels/presentation.xml.rels' => OoxmlFixture::rels([['rId1', 'slide', 'notesSlides/notesSlide1.xml']])]), 'x.pptx'],
			'pptx: relationship type changed' => [OoxmlFixture::replace($pptx, ['ppt/_rels/presentation.xml.rels' => OoxmlFixture::rels([['rId1', 'slideMaster', 'slides/slide1.xml']])]), 'x.pptx'],
			'pptx: content type changed' => [OoxmlFixture::replace($pptx, ['[Content_Types].xml' => OoxmlFixture::types(['ppt/presentation.xml' => OoxmlFixture::PPTX . '.main+xml',
				'ppt/slides/slide1.xml' => 'application/vnd.openxmlformats-officedocument.presentationml.slideMaster+xml'])]), 'x.pptx'],
			'pptx: root changed' => [OoxmlFixture::replace($pptx, ['ppt/slides/slide1.xml' => '<?xml version="1.0"?><p:sldMaster ' . $p . '><p:cSld><p:spTree>'
				. OoxmlFixture::shape('', 'mestre') . '</p:spTree></p:cSld></p:sldMaster>']), 'x.pptx'],
			default => [OoxmlFixture::replace($pptx, ['ppt/slides/_rels/slide1.xml.rels' => OoxmlFixture::rels([['rIdN', 'notesSlide', 'slide1.xml']])]), 'x.pptx'],
		};
	}

	/** @param string $bytes the file @param string $name its name @return array<string,mixed> what files_read builds */
	private function tool(string $bytes, string $name): array {
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'mcp'));
		$memory = $this->createMock(MemoryLimit::class);
		$memory->method('value')->willReturn('-1');
		return (new ToolTextContent(new TextExtractor($temp, new FileReadLimit((new InMemoryConfig())->mock($this), $memory))))->fromBytes($bytes, $name, '');
	}

	/** The fixtures declare their parts the way Office does: worksheets and slides carry their own content type. */
	public function testFixturesDeclareTheirPartTypes(): void {
		$xlsx = OoxmlFixture::xlsx(['S' => '']);
		self::assertStringContainsString(self::WORKSHEET, (string)$this->part($xlsx, '[Content_Types].xml'));
		self::assertStringContainsString(self::SLIDE, (string)$this->part(OoxmlFixture::pptx([[OoxmlFixture::shape('', 'a'), null]]), '[Content_Types].xml'));
	}

	/** @param string $bytes a package @param string $name a part @return string|false that part */
	private function part(string $bytes, string $name): string|false {
		$path = (string)tempnam(sys_get_temp_dir(), 'pt');
		file_put_contents($path, $bytes);
		$zip = new \ZipArchive();
		$zip->open($path);
		$content = $zip->getFromName($name);
		$zip->close();
		unlink($path);
		return $content;
	}
}
