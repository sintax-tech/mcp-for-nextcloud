<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Pptx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Office\OfficeDocumentText;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use OCA\Mcp\Modules\Files\Office\Pptx\PptxDocument;
use OCA\Mcp\Modules\Files\Office\PptxText;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

/** Unit tests for PPTX scanning, run-preserving replacement, refusals and byte-for-byte package preservation. */
final class PptxDocumentTest extends TestCase {
	private const P_NS = 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
	private const MAX_BYTES = FileReadLimit::DEFAULT_MAX_BYTES;

	private OfficePackages $packages;
	private PptxDocument $pptx;

	/** @return void initializes real OfficePackages over tempnam */
	protected function setUp(): void {
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn (): string|false => tempnam(sys_get_temp_dir(), 'mcp-pptx-'));
		$this->packages = new OfficePackages($temp);
		$this->pptx = new PptxDocument($this->packages);
	}

	/** Input ceilings count bytes, and replacement cannot introduce DrawingML breaks. */
	public function testInputLimitsAndBreaksRefuse(): void {
		foreach ([['', 'x'], [str_repeat('é', 8193), 'x'], ['x', str_repeat('é', 32769)], ['x', "a\nb"], ['x', "a\tb"]] as [$find, $replace]) {
			try {
				\OCA\Mcp\Modules\Files\Office\Pptx\PptxParagraph::validateText($find, $replace);
				self::fail('Expected input refusal');
			} catch (ToolFailure) {
				self::assertTrue(true);
			}
		}
	}

	/** A single dense paragraph must refuse before materializing every occurrence. */
	public function testMoreThanOneHundredOccurrencesRefuses(): void {
		$bytes = OoxmlFixture::pptx([[self::namedShape('Dense', '<a:p><a:r><a:t>' . str_repeat('x', 101) . '</a:t></a:r></a:p>'), null]]);
		$this->expectException(ToolFailure::class);
		$this->pptx->prepare($bytes, 'x', 'y', null, null, false, self::MAX_BYTES);
	}

	/** XML 1.0 forbidden codepoints are refused rather than silently destroying the run. */
	public function testXmlForbiddenCharactersRefuse(): void {
		foreach (["\u{FFFE}", "\u{FFFF}", "\x01"] as $char) {
			try {
				\OCA\Mcp\Modules\Files\Office\Pptx\PptxParagraph::validateText('old', 'X' . $char . 'Y');
				self::fail('XML-forbidden input accepted');
			} catch (ToolFailure) { self::assertTrue(true); }
		}
	}

	/** Names in structured plans are bounded as well as names in human-readable plans. */
	public function testShapeNameIsBoundedAndNoXmlSpaceIsAdded(): void {
		$bytes = OoxmlFixture::pptx([[self::namedShape(str_repeat('é', 1000), '<a:p><a:r><a:t>old</a:t></a:r></a:p>'), null]]);
		$r = $this->pptx->prepare($bytes, 'old', ' new ', null, null, false, self::MAX_BYTES);
		self::assertLessThanOrEqual(120, mb_strlen($r['selected']['shape']));
		$pkg = $this->packages->open($r['bytes']);
		try { self::assertStringNotContainsString('xml:space', $pkg->part('ppt/slides/slide1.xml')); }
		finally { $pkg->close(); }
	}

	/** Table-only matches give a specific unsupported editing refusal. */
	public function testTableOnlyMatchRefusesExplicitly(): void {
		$xml = '<p:graphicFrame><a:graphic><a:graphicData><a:tbl><a:tr><a:tc><a:txBody><a:p><a:r><a:t>Table text</a:t></a:r></a:p></a:txBody></a:tc></a:tr></a:tbl></a:graphicData></a:graphic></p:graphicFrame>';
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('table');
		$this->pptx->prepare(OoxmlFixture::pptx([[$xml, null]]), 'Table text', 'x', null, null, false, self::MAX_BYTES);
	}

	/** A search crossing DrawingML tab reports an inline boundary, not a paragraph. */
	public function testTabBoundaryHasSpecificRefusal(): void {
		$xml = self::namedShape('Title', '<a:p><a:r><a:t>A</a:t></a:r><a:tab/><a:r><a:t>B</a:t></a:r></a:p>');
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('tab');
		$this->pptx->prepare(OoxmlFixture::pptx([[$xml, null]]), "A\tB", 'x', null, null, false, self::MAX_BYTES);
	}

	/** Malformed nesting must not shift the index used to edit a later shape. */
	public function testNestedShapeCannotShiftTheSelectedOccurrence(): void {
		$inner = self::namedShape('inner', '<a:p><a:r><a:t>needle inner</a:t></a:r></a:p>');
		$outer = self::namedShape('outer', $inner . '<a:p><a:r><a:t>outer</a:t></a:r></a:p>');
		$third = self::namedShape('third', '<a:p><a:r><a:t>needle third</a:t></a:r></a:p>');
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('unexpected slide structure');
		$this->pptx->prepare(OoxmlFixture::pptx([[$outer . $third, null]]), 'needle', 'ok', null, 2, false, self::MAX_BYTES);
	}

	/** Nested markup cannot hide an earlier editable match or be erased by text replacement. */
	public function testDrawingTextWithAnElementChildIsRefused(): void {
		$body = '<a:p><a:r><a:t>AAA<x:y xmlns:x="urn:test">needle</x:y></a:t></a:r>'
			. '<a:r><a:t> needle</a:t></a:r></a:p>';
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('unexpected slide structure');
		$this->pptx->prepare(OoxmlFixture::pptx([[self::namedShape('Title', $body), null]]), 'needle', 'ok', null, 1, false, self::MAX_BYTES);
	}

	/** The DOM must agree with the scanned paragraph even when malformed markup lies outside a:t. */
	public function testParagraphIdentityMismatchRefusesBeforePlanning(): void {
		$body = '<a:p><a:fld><x:wrapper xmlns:x="urn:test"><a:t>unseen</a:t></x:wrapper></a:fld>'
			. '<a:r><a:t>needle</a:t></a:r></a:p>';
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('could not be verified before writing');
		$this->pptx->prepare(OoxmlFixture::pptx([[self::namedShape('Title', $body), null]]), 'needle', 'ok', null, null, false, self::MAX_BYTES);
	}

	/** Conflicting note placeholders must not shift editing to a different shape with the same identity. */
	public function testRepeatedNotesPlaceholderIsRefused(): void {
		$shape = self::namedShape('Notes', '<a:p><a:r><a:t>needle</a:t></a:r></a:p>', 'body');
		$duplicate = str_replace('</p:nvPr>', '<p:ph type="sldNum"/></p:nvPr>', $shape);
		$bytes = OoxmlFixture::pptx([['', $duplicate . $shape]]);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('unexpected slide structure');
		$this->pptx->prepare($bytes, 'needle', 'ok', null, null, true, self::MAX_BYTES);
	}

	/** Repeated nonvisual shape properties are ambiguous even when their labels agree. */
	public function testRepeatedShapePropertiesRefuseBeforePlanning(): void {
		$body = self::namedShape('Title', '<a:p><a:r><a:t>needle</a:t></a:r></a:p>');
		$body = str_replace('</p:nvSpPr>', '<p:cNvPr id="99" name="Title"/></p:nvSpPr>', $body);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('unexpected slide structure');
		$this->pptx->prepare(OoxmlFixture::pptx([[$body, null]]), 'needle', 'ok', null, null, false, self::MAX_BYTES);
	}

	/** Both duplicated metadata and duplicated text bodies must fail before scanning an occurrence. */
	public function testRepeatedShapeChildrenAreRefused(): void {
		$shape = self::namedShape('Title', '<a:p><a:r><a:t>needle</a:t></a:r></a:p>');
		foreach (['<p:nvSpPr/>', '<p:txBody/>'] as $duplicate) {
			$bytes = OoxmlFixture::pptx([[str_replace('</p:sp>', $duplicate . '</p:sp>', $shape), null]]);
			try {
				$this->pptx->prepare($bytes, 'needle', 'ok', null, null, false, self::MAX_BYTES);
				self::fail('Expected a structural refusal');
			} catch (ToolFailure $error) {
				self::assertStringContainsString('unexpected slide structure', $error->getMessage());
			}
		}
	}

	/** The limit identifies the specific notes part and offers a way to search other parts. */
	public function testOversizedNotesIdentifyTheirSlideAndCanBeExcluded(): void {
		$shape = self::namedShape('Title', '<a:p><a:r><a:t>needle</a:t></a:r></a:p>');
		$bytes = OoxmlFixture::pptx([[$shape, null], ['', str_repeat('<?a?>b', 95000)]]);
		$selected = $this->pptx->prepare($bytes, 'needle', 'ok', 1, null, true, self::MAX_BYTES);
		self::assertSame(1, $selected['selected']['slide']);

		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('Speaker notes for slide 2 exceed the safe XML limit. Search without notes or select another slide.');
		$this->pptx->prepare($bytes, 'needle', 'ok', null, null, true, self::MAX_BYTES);
	}

	/** Two slide relationships cannot claim the same notes part. */
	public function testSharedNotesPartIsRefused(): void {
		$shape = self::namedShape('Title', '<a:p><a:r><a:t>needle</a:t></a:r></a:p>');
		$bytes = OoxmlFixture::pptx([[$shape, $shape], [$shape, $shape]]);
		$package = $this->packages->open($bytes);
		try {
			$rels = 'ppt/slides/_rels/slide1.xml.rels';
			$bytes = $this->packages->rewrite($package, [
				$rels => str_replace('notesSlide1.xml', 'notesSlide2.xml', $package->part($rels)),
			]);
		} finally {
			$package->close();
		}

		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('unexpected slide structure');
		$this->pptx->prepare($bytes, 'needle', 'ok', 1, null, true, self::MAX_BYTES);
	}

	/** The explicitly selected slide gets a refusal for that slide, without instructions to edit another. */
	public function testSelectedOversizedSlideHasASpecificRefusal(): void {
		$bytes = OoxmlFixture::pptx([['', null], [str_repeat('<?a?>b', 95000), null]]);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('Slide 2 cannot be edited safely because it exceeds the XML limit.');
		$this->pptx->prepare($bytes, 'needle', 'ok', 2, null, false, self::MAX_BYTES);
	}

	/** A segment refusal identifies the notes and slide where the bound was crossed. */
	public function testSegmentLimitNamesTheNotesAndTheSlide(): void {
		$notes = self::namedShape('Notes', '<a:p>' . str_repeat('<a:tab/>', 56000) . '</a:p>', 'body');
		$bytes = OoxmlFixture::pptx([['', null], ['', $notes]]);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('Speaker notes for slide 2 have too many text segments to edit safely. Specify a slide to narrow the search.');
		$this->pptx->prepare($bytes, 'needle', 'ok', null, null, true, self::MAX_BYTES);
	}

	/** The global paragraph cap can be crossed by two individually valid parts. */
	public function testParagraphLimitReportsTheTotalAndTheCurrentPart(): void {
		$shape = self::namedShape('Title', str_repeat('<a:p/>', 50001));
		$bytes = OoxmlFixture::pptx([[$shape, null], [$shape, null]]);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('The total paragraph limit for this search was exceeded on slide 2. Specify a slide to narrow the search.');
		$this->pptx->prepare($bytes, 'needle', 'ok', null, null, false, self::MAX_BYTES);
	}

	/** The content type of a slide relationship target must identify a slide, even with a valid slide root. */
	public function testSlideTargetWithWrongContentTypeIsRefused(): void {
		$type = 'application/vnd.openxmlformats-officedocument.presentationml';
		$bytes = $this->richPptx(['[Content_Types].xml' => OoxmlFixture::types([
			'ppt/presentation.xml' => $type . '.presentation.main+xml',
			'ppt/slides/slide1.xml' => $type . '.slide+xml',
			'ppt/slides/slide2.xml' => $type . '.slideLayout+xml',
		])]);
		$this->expectFailure(fn () => $this->pptx->prepare($bytes, 'Untouched Slide', 'ok', null, null, false, self::MAX_BYTES), 'unexpected slide structure');
	}

	/** The shared MIME lookup accepts case differences but the editor still rejects ambiguous declarations. */
	public function testSlideContentTypeLookupIgnoresCaseAndRejectsDuplicates(): void {
		$type = 'application/vnd.openxmlformats-officedocument.presentationml';
		$types = [
			'ppt/presentation.xml' => $type . '.presentation.main+xml',
			'PPT/SLIDES/SLIDE1.XML' => strtoupper($type . '.slide+xml'),
			'ppt/slides/slide2.xml' => $type . '.slide+xml',
		];
		$bytes = $this->richPptx(['[Content_Types].xml' => OoxmlFixture::types($types)]);
		$result = $this->pptx->prepare($bytes, 'Deck Title', 'Updated', null, null, false, self::MAX_BYTES);
		self::assertSame('Updated', $result['expectedParagraph']);

		$types['ppt/slides/slide1.xml'] = $type . '.slideLayout+xml';
		$bytes = $this->richPptx(['[Content_Types].xml' => OoxmlFixture::types($types)]);
		$this->expectFailure(fn () => $this->pptx->prepare($bytes, 'Deck Title', 'ok', null, null, false, self::MAX_BYTES), 'unexpected slide structure');
	}

	/** An unrelated relationship URI cannot authorize editing just because it ends in slide. */
	public function testSlideRelationshipRequiresTheWholeOfficeUri(): void {
		$rels = OoxmlFixture::rels([
			['rId1', 'slide', 'slides/slide1.xml'],
			['rId2', 'slide', 'slides/slide2.xml'],
		]);
		$rels = str_replace('http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide', 'https://example.invalid/slide', $rels);
		$bytes = $this->richPptx(['ppt/_rels/presentation.xml.rels' => $rels]);
		$this->expectFailure(fn () => $this->pptx->prepare($bytes, 'Deck Title', 'ok', null, null, false, self::MAX_BYTES), 'unexpected slide structure');
	}

	/** A matching relationship and MIME type do not make a layout root editable as a slide. */
	public function testSlideTargetWithLayoutRootIsRefused(): void {
		$bytes = $this->richPptx(['ppt/slides/slide2.xml' => '<p:sldLayout ' . self::P_NS . '><p:cSld><p:spTree>'
			. self::namedShape('Layout title', '<a:p><a:r><a:t>Layout text</a:t></a:r></a:p>') . '</p:spTree></p:cSld></p:sldLayout>']);
		$this->expectFailure(fn () => $this->pptx->prepare($bytes, 'Layout text', 'ok', null, null, false, self::MAX_BYTES), 'unexpected slide structure');
	}

	/** A notes relationship may not point at the main presentation part. */
	public function testNotesTargetWithWrongContentTypeIsRefused(): void {
		$bytes = $this->richPptx(['ppt/slides/_rels/slide1.xml.rels' => OoxmlFixture::rels([
			['rIdN', 'notesSlide', '../presentation.xml'],
		])]);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('unexpected slide structure');
		$this->pptx->prepare($bytes, 'Deck Title', 'ok', 1, null, true, self::MAX_BYTES);
	}

	/** The notes XML must have the notes root even when the registered MIME type is correct. */
	public function testNotesTargetWithSlideRootIsRefused(): void {
		$bytes = $this->richPptx([
			'ppt/slides/_rels/slide1.xml.rels' => OoxmlFixture::rels([['rIdN', 'notesSlide', '../notesSlides/notesSlide1.xml']]),
			'ppt/notesSlides/notesSlide1.xml' => '<p:sld ' . self::P_NS . '/>',
		]);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('unexpected slide structure');
		$this->pptx->prepare($bytes, 'Deck Title', 'ok', 1, null, true, self::MAX_BYTES);
	}

	/** Excluding notes can help when the notes part itself exceeds the remaining budget. */
	public function testFilteredTotalBudgetRefusalSuggestsExcludingOversizedNotes(): void {
		$bytes = $this->pptxWithXmlPadding([
			'ppt/presentation.xml' => 3900000,
			'ppt/slides/slide1.xml' => 4400000,
			'ppt/notesSlides/notesSlide1.xml' => 4400000,
		]);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessageMatches('/^The total XML search budget was exceeded\. Search without notes to edit only the slide\.$/');
		$this->pptx->prepare($bytes, 'needle', 'ok', 1, null, true, self::MAX_BYTES);
	}

	/** Excluding notes cannot help when the slide already exceeds the budget after navigation. */
	public function testFilteredTotalBudgetRefusalDoesNotSuggestExcludingNotesWhenSlideExceedsBudget(): void {
		$bytes = $this->pptxWithXmlPadding([
			'[Content_Types].xml' => 5700000,
			'ppt/presentation.xml' => 5700000,
			'ppt/slides/slide1.xml' => 1600000,
		]);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessageMatches('/^The total XML search budget was exceeded\. The selected slide cannot be edited safely\.$/');
		$this->pptx->prepare($bytes, 'needle', 'ok', 1, null, true, self::MAX_BYTES);
	}

	/** A large slide in a media-heavy deck can be excluded by filtering to the intended slide. */
	public function testArchiveBudgetIdentifiesSlideAndFilterAllowsEdit(): void {
		$bytes = $this->pptxWithXmlPadding(['ppt/slides/slide2.xml' => 3500000], 15 * 1024 * 1024);
		$this->expectFailure(fn () => $this->pptx->prepare($bytes, 'Q3 results', 'Q4 results', null, null, false, self::MAX_BYTES),
			'Slide 1 exceeds the safe XML limit for this file size. Specify a slide to narrow the search.');
		$result = $this->pptx->prepare($bytes, 'Q3 results', 'Q4 results', 2, null, false, self::MAX_BYTES);
		self::assertSame(2, $result['selected']['slide']);
		self::assertSame('Q4 results', $result['expectedParagraph']);
	}

	/** A selected slide over budget gives the user an alternative to filtering again. */
	public function testArchiveBudgetOffersAnAlternativeForTheSelectedSlide(): void {
		$bytes = $this->pptxWithXmlPadding(['ppt/slides/slide2.xml' => 3500000], 15 * 1024 * 1024);
		$this->expectFailure(fn () => $this->pptx->prepare($bytes, 'needle', 'new', 1, null, false, self::MAX_BYTES),
			'Slide 1 exceeds the safe XML limit for this file size. Reduce embedded media or use the Nextcloud editor.');
	}

	/** An explicitly selected slide remains editable when oversized notes are excluded. */
	public function testArchiveBudgetIdentifiesNotesAndExcludingNotesAllowsEdit(): void {
		$bytes = $this->pptxWithXmlPadding(['ppt/notesSlides/notesSlide2.xml' => 3500000], 15 * 1024 * 1024);
		$this->expectFailure(fn () => $this->pptx->prepare($bytes, 'needle', 'new', 1, null, true, self::MAX_BYTES),
			'Speaker notes for slide 1 exceed the safe XML limit for this file size. Search without notes to edit only the slide.');
		$result = $this->pptx->prepare($bytes, 'needle', 'new', 1, null, false, self::MAX_BYTES);
		self::assertSame('new', $result['expectedParagraph']);
	}

	/** A replacement that outgrows the XML budget is refused before the edited archive is built. */
	public function testArchiveBudgetOffersAnAlternativeWhenRewriting(): void {
		$bytes = $this->pptxWithXmlPadding(['ppt/slides/slide2.xml' => 3320000], 15 * 1024 * 1024);
		$this->expectFailure(fn () => $this->pptx->prepare($bytes, 'needle', str_repeat('x', 65536), 1, null, false, self::MAX_BYTES),
			'Reduce embedded media or use the Nextcloud editor.');
	}

	/** The verification refusal suggests ways to edit when there is no search scope to narrow. */
	public function testArchiveBudgetOffersAnAlternativeWhenVerifying(): void {
		$part = 'ppt/slides/slide2.xml';
		$bytes = $this->pptxWithXmlPadding([$part => 3500000], 15 * 1024 * 1024);
		$this->expectFailure(fn () => $this->pptx->verifyParagraph($bytes, $part, false, 0, 0, 'needle'),
			'Reduce embedded media or use the Nextcloud editor.');
	}

	/** Markup compatibility in any relationship part is refused, including parts outside the slide path. */
	public function testCompatibilityInUnusedRelationshipsIsRefused(): void {
		$bytes = $this->richPptx(['ppt/_rels/unused.xml.rels' =>
			'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"'
			. ' xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"><mc:AlternateContent/></Relationships>']);
		$this->expectFailure(fn () => $this->pptx->prepare($bytes, 'Deck Title', 'ok', 1, null, false, self::MAX_BYTES),
			'markup compatibility in its package relationships');
	}

	/** Replaces one passage in presentation order even when zip slide numbers are reversed. */
	public function testReplacesInPresentationOrderAndVerifiesParagraph(): void {
		$bytes = OoxmlFixture::pptx([
			[self::namedShape('Title 1', '<a:p><a:r><a:t>Opening Draft</a:t></a:r></a:p>'), null],
			[self::namedShape('Body 2', '<a:p><a:r><a:t>Second Slide</a:t></a:r></a:p>'), null],
		]);

		$result = $this->pptx->prepare($bytes, 'Opening Draft', 'Final Opening', null, null, false, self::MAX_BYTES);

		self::assertFalse($result['ambiguous']);
		self::assertSame(1, $result['selected']['slide']);
		self::assertSame('slide', $result['selected']['location']);
		self::assertSame('Title 1', $result['selected']['shape']);
		self::assertSame('ppt/slides/slide2.xml', $result['selected']['part']);
		self::assertSame('Final Opening', $result['expectedParagraph']);
		self::assertTrue($this->pptx->verifyParagraph($result['bytes'], 'ppt/slides/slide2.xml', false, 0, 0, 'Final Opening'));
		self::assertFalse($this->pptx->verifyParagraph($bytes, 'ppt/slides/slide2.xml', false, 0, 0, 'Final Opening'));

		$pkg = $this->packages->open($result['bytes']);
		try {
			$extracted = PptxText::extract($pkg);
			self::assertStringContainsString("## Slide 1\nFinal Opening", $extracted);
			self::assertStringContainsString("## Slide 2\nSecond Slide", $extracted);
		} finally {
			$pkg->close();
		}
	}

	/** Split across multiple a:r runs keeps the first run's rPr, drops intermediate runs and keeps untouched suffix formatting. */
	public function testSplitAcrossMultipleRunsPreservesFirstRunFormattingAndUntouchedSuffix(): void {
		$para = '<a:p><a:pPr algn="ctr"/>'
			. '<a:r><a:rPr lang="en-US" b="1" sz="2400"/><a:t>Hello </a:t></a:r>'
			. '<a:r><a:rPr lang="en-US" u="sng"/><a:t>old</a:t></a:r>'
			. '<a:r><a:rPr lang="en-US" i="1"/><a:t> world today</a:t></a:r>'
			. '</a:p>';
		$bytes = OoxmlFixture::pptx([[self::namedShape('Banner', $para), null]]);

		$result = $this->pptx->prepare($bytes, 'Hello old world', 'Welcome & <Team>', null, null, false, self::MAX_BYTES);
		$pkg = $this->packages->open($result['bytes']);
		try {
			$xml = $pkg->part('ppt/slides/slide1.xml');
			$dom = OfficeXml::dom($xml);
			$runs = $dom->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/main', 'r');
			self::assertSame(2, $runs->length, 'middle run removed, first and suffix run kept');
			$firstRpr = $runs->item(0)?->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/main', 'rPr')->item(0);
			self::assertSame('1', $firstRpr?->attributes?->getNamedItem('b')?->nodeValue);
			self::assertSame('Welcome & <Team>', $runs->item(0)?->textContent);
			$secondRpr = $runs->item(1)?->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/main', 'rPr')->item(0);
			self::assertSame('1', $secondRpr?->attributes?->getNamedItem('i')?->nodeValue);
			self::assertSame(' today', $runs->item(1)?->textContent);
			self::assertStringContainsString('Welcome &amp; &lt;Team&gt;', $xml);
		} finally {
			$pkg->close();
		}
	}

	/** Bidi overrides and C0/C1 controls are stripped from replacement text before writing XML. */
	public function testNeutralizesControlAndBidiCharactersInReplacement(): void {
		$bytes = OoxmlFixture::pptx([[self::namedShape('Box', '<a:p><a:r><a:t>Budget</a:t></a:r></a:p>'), null]]);

		$result = $this->pptx->prepare($bytes, 'Budget', "Safe\u{202E}Text\u{0085}", null, null, false, self::MAX_BYTES);

		self::assertSame('SafeText', $result['selected']['after']);
		self::assertTrue($this->pptx->verifyParagraph($result['bytes'], 'ppt/slides/slide1.xml', false, 0, 0, 'SafeText'));
	}

	/** Notes are ignored unless notes=true, and non-notes placeholders (sldNum, dt, ftr, hdr, sldImg) are excluded. */
	public function testSpeakerNotesSearchedOnlyWhenEnabledAndNonNotesPlaceholdersExcluded(): void {
		$slideBody = self::namedShape('Title', '<a:p><a:r><a:t>Visible Slide</a:t></a:r></a:p>');
		$notesBody = OoxmlFixture::shape('sldNum', 'Cue')
			. OoxmlFixture::shape('dt', 'Cue')
			. OoxmlFixture::shape('ftr', 'Cue')
			. OoxmlFixture::shape('hdr', 'Cue')
			. self::namedShape('Notes Placeholder', '<a:p><a:r><a:t>Speaker Cue here</a:t></a:r></a:p>', 'body');
		$bytes = OoxmlFixture::pptx([[$slideBody, $notesBody]]);

		$this->expectFailure(fn () => $this->pptx->prepare($bytes, 'Cue', 'Updated', null, null, false, self::MAX_BYTES), 'not found');

		$result = $this->pptx->prepare($bytes, 'Cue', 'Updated', null, null, true, self::MAX_BYTES);
		self::assertFalse($result['ambiguous']);
		self::assertSame(1, $result['total'], 'non-notes placeholders were excluded');
		self::assertSame('notes', $result['selected']['location']);
		self::assertSame('Notes Placeholder', $result['selected']['shape']);
		self::assertTrue($this->pptx->verifyParagraph($result['bytes'], 'ppt/notesSlides/notesSlide1.xml', true, 0, 0, 'Speaker Updated here'));
	}

	/** Multiple occurrences without occurrence return an ambiguity list; specifying occurrence or slide targets one match. */
	public function testMultipleOccurrencesListSlideShapeAndContextUntilChosen(): void {
		$bytes = OoxmlFixture::pptx([
			[self::namedShape('Intro', '<a:p><a:r><a:t>Alpha Q1 target</a:t></a:r></a:p>'), null],
			[self::namedShape('Summary', '<a:p><a:r><a:t>Beta Q1 target</a:t></a:r></a:p>'), null],
		]);

		$ambiguous = $this->pptx->prepare($bytes, 'Q1', 'Q2', null, null, false, self::MAX_BYTES);
		self::assertTrue($ambiguous['ambiguous']);
		self::assertCount(2, $ambiguous['matches']);
		self::assertSame(1, $ambiguous['matches'][0]['slide']);
		self::assertSame('Intro', $ambiguous['matches'][0]['shape']);
		self::assertSame('Alpha Q1 target', $ambiguous['matches'][0]['context_before']);
		self::assertSame(2, $ambiguous['matches'][1]['slide']);
		self::assertSame('Summary', $ambiguous['matches'][1]['shape']);

		$second = $this->pptx->prepare($bytes, 'Q1', 'Q2', null, 2, false, self::MAX_BYTES);
		self::assertFalse($second['ambiguous']);
		self::assertSame(2, $second['selected']['slide']);
		self::assertTrue($this->pptx->verifyParagraph($second['bytes'], 'ppt/slides/slide1.xml', false, 0, 0, 'Beta Q2 target'));
		self::assertTrue($this->pptx->verifyParagraph($second['bytes'], 'ppt/slides/slide2.xml', false, 0, 0, 'Alpha Q1 target'));

		$bySlide = $this->pptx->prepare($bytes, 'Q1', 'Q3', 1, null, false, self::MAX_BYTES);
		self::assertFalse($bySlide['ambiguous']);
		self::assertSame(1, $bySlide['selected']['slide']);
		self::assertTrue($this->pptx->verifyParagraph($bySlide['bytes'], 'ppt/slides/slide2.xml', false, 0, 0, 'Alpha Q3 target'));
	}

	/** Refuses matches crossing paragraphs (a:p) or touching dynamic fields (a:fld). */
	public function testRefusesParagraphAndFieldCrossings(): void {
		$twoParas = self::namedShape('Multi', '<a:p><a:r><a:t>First </a:t></a:r></a:p><a:p><a:r><a:t>Second</a:t></a:r></a:p>');
		$withField = self::namedShape('Footer', '<a:p><a:r><a:t>Page </a:t></a:r><a:fld id="{1}" type="slidenum"><a:t>3</a:t></a:fld><a:r><a:t> of 10</a:t></a:r></a:p>');
		$bytes = OoxmlFixture::pptx([[$twoParas . $withField, null]]);

		foreach (["First \nSecond", 'First Second'] as $crossPara) {
			$this->expectFailure(fn () => $this->pptx->prepare($bytes, $crossPara, 'Merged', null, null, false, self::MAX_BYTES), 'paragraph');
		}
		foreach (['Page 3 of 10', '3'] as $crossField) {
			$this->expectFailure(fn () => $this->pptx->prepare($bytes, $crossField, '4', null, null, false, self::MAX_BYTES), 'field');
		}
	}

	/** Refuses encrypted, digitally signed, malformed, DTD, non-PPTX, over-ceiling and out-of-range inputs. */
	public function testRefusesEncryptedSignedMalformedDtdNonPptxOverCeilingAndOutOfRange(): void {
		$this->expectFailure(fn () => $this->pptx->prepare("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1encrypted", 'a', 'b', null, null, false, self::MAX_BYTES), 'encrypted');
		$this->expectFailure(fn () => $this->pptx->prepare('not a zip', 'a', 'b', null, null, false, self::MAX_BYTES), 'malformed');

		$docx = OoxmlFixture::zip(OoxmlFixture::docxParts());
		$this->expectFailure(fn () => $this->pptx->prepare($docx, 'Olá', 'Oi', null, null, false, self::MAX_BYTES), 'PowerPoint');

		$signed = $this->richPptx(['_xmlsignatures/origin.sigs' => '<sigs/>']);
		$this->expectFailure(fn () => $this->pptx->prepare($signed, 'Deck Title', 'New', null, null, false, self::MAX_BYTES), 'signed');

		$dtdSlide = '<?xml version="1.0"?><!DOCTYPE sld [<!ENTITY x "y">]><p:sld ' . self::P_NS . '><p:cSld><p:spTree/></p:cSld></p:sld>';
		$dtd = $this->richPptx(['ppt/slides/slide1.xml' => $dtdSlide]);
		$this->expectFailure(fn () => $this->pptx->prepare($dtd, 'Deck', 'New', null, null, false, self::MAX_BYTES), 'XML');

		$normal = $this->richPptx();
		$this->expectFailure(fn () => $this->pptx->prepare($normal, 'Deck Title', 'New', null, null, false, 100), 'limit');
		$this->expectFailure(fn () => $this->pptx->prepare($normal, 'Deck Title', 'New', 5, null, false, self::MAX_BYTES), 'Slide 5');
		$this->expectFailure(fn () => $this->pptx->prepare($normal, 'Deck Title', 'New', null, 3, false, self::MAX_BYTES), 'Occurrence 3');
		$this->expectFailure(fn () => $this->pptx->prepare($normal, "\xFF\xFE", 'New', null, null, false, self::MAX_BYTES), 'UTF-8');
	}

	/** Preserves layouts, masters, themes, media, macros and untouched slides byte-for-byte after rewrite. */
	public function testPreservesLayoutsMastersThemesMediaAndMacrosByteForByte(): void {
		$vba = "VBA-BINARY-\x00\x01\x02-KEEP";
		$original = $this->richPptx(['ppt/vbaProject.bin' => $vba], true);

		$result = $this->pptx->prepare($original, 'Deck Title', 'Updated Title', null, null, false, self::MAX_BYTES);
		self::assertTrue($result['macros']);

		$beforePkg = $this->packages->open($original);
		$afterPkg = $this->packages->open($result['bytes']);
		try {
			self::assertSame(array_column($beforePkg->entries(), 'name'), array_column($afterPkg->entries(), 'name'));
			foreach ($beforePkg->entries() as $i => $entry) {
				$name = $entry['name'];
				$afterEntry = $afterPkg->entries()[$i];
				self::assertSame($entry['method'], $afterEntry['method'], $name . ' compression method preserved');
				self::assertSame($entry['mtime'], $afterEntry['mtime'], $name . ' mtime preserved');
				if ($name === 'ppt/slides/slide1.xml') {
					self::assertNotSame($beforePkg->part($name), $afterPkg->part($name));
					continue;
				}
				self::assertSame($beforePkg->part($name), $afterPkg->part($name), $name . ' preserved byte for byte');
			}
			self::assertSame($vba, $afterPkg->part('ppt/vbaProject.bin'));
		} finally {
			$beforePkg->close();
			$afterPkg->close();
		}
	}

	/** Grouped shapes (p:grpSp/p:sp/p:txBody) are found and replaced cleanly. */
	public function testReplacesTextInsideGroupedShapes(): void {
		$grouped = '<p:grpSp><p:nvGrpSpPr><p:cNvPr id="2" name="Group 1"/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr/>'
			. self::namedShape('Grouped Label', '<a:p><a:r><a:t>Draft Tag</a:t></a:r></a:p>')
			. '</p:grpSp>';
		$bytes = OoxmlFixture::pptx([[$grouped, null]]);

		$result = $this->pptx->prepare($bytes, 'Draft Tag', 'Approved', null, null, false, self::MAX_BYTES);

		self::assertSame('Grouped Label', $result['selected']['shape']);
		self::assertTrue($this->pptx->verifyParagraph($result['bytes'], 'ppt/slides/slide1.xml', false, 0, 0, 'Approved'));
	}

	/**
	 * @param callable(): mixed $fn operation expected to fail
	 * @param string $needle substring expected in the ToolFailure message
	 */
	private function expectFailure(callable $fn, string $needle): void {
		try {
			$fn();
			self::fail('Expected ToolFailure containing: ' . $needle);
		} catch (ToolFailure $e) {
			self::assertStringContainsStringIgnoringCase($needle, $e->getMessage());
		}
	}

	/** @param array<string,int> $padding XML padding per part @param int $mediaBytes stored video payload @return string archive with large XML parts */
	private function pptxWithXmlPadding(array $padding, int $mediaBytes = 0): string {
		$package = $this->packages->open(OoxmlFixture::pptx($mediaBytes > 0
			? [[OoxmlFixture::shape('', 'needle'), ''], [OoxmlFixture::shape('', 'Q3 results'), null]]
			: [[OoxmlFixture::shape('', 'needle'), '']]));
		try {
			$parts = [];
			foreach ($package->entries() as $entry) {
				$name = $entry['name'];
				$xml = $package->part($name);
				$length = $padding[$name] ?? 0;
				$parts[$name] = $mediaBytes > 0 && $length > 0
					? str_replace('</p:cSld>', '</p:cSld><p:extLst><p:ext uri="test">' . str_repeat('x', $length) . '</p:ext></p:extLst>', $xml)
					: $xml . str_repeat(' ', $length);
			}
			if ($mediaBytes > 0) {
				$parts['ppt/media/video.mp4'] = random_bytes($mediaBytes);
				$padding['ppt/media/video.mp4'] = 1;
			}
			// Store padded parts as-is to exercise the XML budget rather than the ZIP compression ratio.
			return OoxmlFixture::zip($parts, $padding);
		} finally {
			$package->close();
		}
	}

	/**
	 * @param array<string, string> $extra extra or overridden parts
	 * @param bool $macroEnabled whether to mark presentation content type as macroEnabled
	 * @return string real PPTX archive carrying layout, master, theme, media and two slides
	 */
	private function richPptx(array $extra = [], bool $macroEnabled = false): string {
		$mainType = $macroEnabled
			? 'application/vnd.ms-powerpoint.presentation.macroEnabled.main+xml'
			: OfficeDocumentText::PPTX . '.main+xml';
		$parts = [
			'[Content_Types].xml' => OoxmlFixture::types([
				'ppt/presentation.xml' => $mainType,
				'ppt/slides/slide1.xml' => 'application/vnd.openxmlformats-officedocument.presentationml.slide+xml',
				'ppt/slides/slide2.xml' => 'application/vnd.openxmlformats-officedocument.presentationml.slide+xml',
				'ppt/notesSlides/notesSlide1.xml' => 'application/vnd.openxmlformats-officedocument.presentationml.notesSlide+xml',
			]),
			'_rels/.rels' => OoxmlFixture::rels([['rId0', 'officeDocument', 'ppt/presentation.xml']]),
			'ppt/presentation.xml' => '<?xml version="1.0"?><p:presentation ' . self::P_NS . '><p:sldIdLst><p:sldId id="256" r:id="rId1"/><p:sldId id="257" r:id="rId2"/></p:sldIdLst></p:presentation>',
			'ppt/_rels/presentation.xml.rels' => OoxmlFixture::rels([
				['rId1', 'slide', 'slides/slide1.xml'],
				['rId2', 'slide', 'slides/slide2.xml'],
			]),
			'ppt/slides/slide1.xml' => '<?xml version="1.0"?><p:sld ' . self::P_NS . '><p:cSld><p:spTree>'
				. self::namedShape('Title 1', '<a:p><a:r><a:t>Deck Title</a:t></a:r></a:p>')
				. '</p:spTree></p:cSld></p:sld>',
			'ppt/slides/slide2.xml' => '<?xml version="1.0"?><p:sld ' . self::P_NS . '><p:cSld><p:spTree>'
				. self::namedShape('Agenda', '<a:p><a:r><a:t>Untouched Slide</a:t></a:r></a:p>')
				. '</p:spTree></p:cSld></p:sld>',
			'ppt/slideLayouts/slideLayout1.xml' => '<?xml version="1.0"?><p:sldLayout ' . self::P_NS . '/>',
			'ppt/slideMasters/slideMaster1.xml' => '<?xml version="1.0"?><p:sldMaster ' . self::P_NS . '/>',
			'ppt/theme/theme1.xml' => '<?xml version="1.0"?><a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"/>',
			'ppt/media/image1.png' => "\x89PNG\r\n\x1a\n" . str_repeat("\x01\x02", 32),
		];
		return OoxmlFixture::zip($extra + $parts, ['ppt/media/image1.png' => 1]);
	}

	/**
	 * @param string $name cNvPr name attribute
	 * @param string $body inner XML of p:txBody
	 * @param string $placeholder optional placeholder type
	 * @return string one p:sp element
	 */
	private static function namedShape(string $name, string $body, string $placeholder = ''): string {
		$ph = $placeholder === '' ? '' : '<p:ph type="' . $placeholder . '"/>';
		return '<p:sp><p:nvSpPr><p:cNvPr id="1" name="' . htmlspecialchars($name, ENT_XML1) . '"/><p:cNvSpPr/><p:nvPr>'
			. $ph . '</p:nvPr></p:nvSpPr><p:txBody>' . $body . '</p:txBody></p:sp>';
	}
}
