<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require dirname(__DIR__, 5) . '/bootstrap.php';

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\Pptx\PptxDocument;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

/** Isolated RSS worker; packages, XML parsing, replacement and pre-plan verification all use production code. */
(new class('probe') extends TestCase {
	/** @return void prints admission for the parent RSS assertion */
	public function probe(): void {
		$size = (int)($GLOBALS['argv'][1] ?? 0);
		$mode = $GLOBALS['argv'][2] ?? 'runs';
		if (isset($GLOBALS['argv'][3]) && str_starts_with($mode, 'generate-')) {
			$this->mediaFixture($size, $mode === 'generate-compressible', $GLOBALS['argv'][3],
				$GLOBALS['argv'][4], (int)$GLOBALS['argv'][5]);
			return;
		}
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'of3-rss'));
		$packages = new OfficePackages($temp);
		if ($mode === 'generate') {
			$this->fixture($packages, $size, $GLOBALS['argv'][4], $GLOBALS['argv'][3]);
			return;
		}
		$document = new PptxDocument($packages);
		$start = hrtime(true);
		try {
			$notes = in_array($mode, ['notes', 'large-parts', 'large-pair'], true);
			$occurrence = match ($mode) { 'matches' => 1, 'large-parts' => 16, 'large-pair' => 2, default => null };
			$replace = $mode === 'matches' ? str_repeat('y', 65536) : 'new';
			$result = $document->prepare(
				file_get_contents($GLOBALS['argv'][3]), 'needle', $replace, null, $occurrence, $notes,
				$mode === 'media' ? 20 * 1024 * 1024 : 50000000,
			);
			if ($mode === 'media') {
				$file = tempnam(sys_get_temp_dir(), 'of3-rss-receipt');
				try {
					file_put_contents($file, $result['bytes']);
					unset($result['bytes']);
					$hit = $result['selected'];
					self::assertTrue($document->verifyParagraph(file_get_contents($file), $hit['part'], false,
						$hit['shapeIndex'], $hit['paragraphIndex'], $result['expectedParagraph']));
				} finally {
					unlink($file);
				}
			}
			if ($mode === 'deck') {
				self::assertSame($size, $result['selected']['slide']);
				self::assertSame('new', $result['expectedParagraph']);
			}
			if ($mode === 'large-pair') {
				self::assertSame('notes', $result['selected']['location']);
			}
			echo "accepted\n";
		} catch (ToolFailure $e) {
			echo 'refused: ' . $e->getMessage() . "\n";
		} finally {
			if (in_array($mode, ['repeated-reference', 'large-parts'], true)) {
				self::assertLessThan(3.0, (hrtime(true) - $start) / 1e9, 'Time spent admitting the search');
			}
		}
	}

	/**
	 * @param OfficePackages $packages package service for fixtures with rewritten references
	 * @param int $size fixture size
	 * @param string $mode fixture topology
	 * @param string $path destination for the prepared presentation
	 * @return void
	 */
	private function fixture(OfficePackages $packages, int $size, string $mode, string $path): void {
		$bytes = match ($mode) {
			'deck' => $this->deck($size),
			'repeated-reference' => $this->repeatedReference($packages, $size),
			'large-parts', 'large-pair' => $this->largeParts($size),
			'dense-parts' => OoxmlFixture::pptx(array_fill(0, $size, [str_repeat('<x/>b', 160000), null])),
			default => $this->part($size, $mode),
		};
		if (!in_array($mode, ['large-parts', 'large-pair', 'repeated-reference', 'dense-parts'], true)) {
			$bytes = $this->store($bytes);
		}
		self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
	}

	/** Builds the archive in the untimed fixture process so test RSS measures only the editor and receipt. */
	private function mediaFixture(int $size, bool $compressible, string $path, string $xmlMode, int $archiveBytes): void {
		file_put_contents($path, $this->store($this->part($size, $xmlMode)));
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path));
		if ($compressible) {
			self::assertTrue($zip->addFromString('ppt/media/compressed.png', str_repeat('p', 7 * 1024 * 1024) . random_bytes(1024 * 1024)));
			self::assertTrue($zip->setCompressionName('ppt/media/compressed.png', ZipArchive::CM_DEFLATE));
		}
		self::assertTrue($zip->close());
		clearstatcache(true, $path);
		$remaining = $archiveBytes - 4096 - filesize($path);
		self::assertTrue($zip->open($path));
		foreach ([intdiv($remaining, 2), $remaining - intdiv($remaining, 2)] as $index => $size) {
			$name = 'ppt/media/image' . $index . '.png';
			self::assertTrue($zip->addFromString($name, random_bytes($size)));
			self::assertTrue($zip->setCompressionName($name, ZipArchive::CM_STORE));
		}
		self::assertTrue($zip->close());
	}

	/** @param string $bytes compressed fixture @return string fixture stored without ZIP compression */
	private function store(string $bytes): string {
		// Store the fixture so the package's compression-ratio guard does not mask the editable-part limit.
		$path = tempnam(sys_get_temp_dir(), 'of3-store');
		try {
			file_put_contents($path, $bytes);
			$zip = new ZipArchive();
			$zip->open($path);
			for ($i = 0; $i < $zip->numFiles; $i++) { $zip->setCompressionIndex($i, ZipArchive::CM_STORE); }
			$zip->close();
			$bytes = file_get_contents($path);
		} finally { unlink($path); }
		return $bytes;
	}

	/** @param OfficePackages $packages editor package service @param int $count references @return string fixture with duplicate slide references */
	private function repeatedReference(OfficePackages $packages, int $count): string {
		$package = $packages->open(OoxmlFixture::pptx([[OoxmlFixture::shape('', 'needle'), null]]));
		try {
			$ids = '';
			for ($i = 0; $i < $count; $i++) {
				$ids .= '<p:sldId id="' . (256 + $i) . '" r:id="rId1"/>';
			}
			$part = 'ppt/presentation.xml';
			$xml = preg_replace('~<p:sldIdLst>.*?</p:sldIdLst>~s', '<p:sldIdLst>' . $ids . '</p:sldIdLst>', $package->part($part));
			return $packages->rewrite($package, [$part => $xml]);
		} finally {
			$package->close();
		}
	}

	/** @param int $count number of slide and notes pairs @return string compressed fixture with large, individually valid XML parts */
	private function largeParts(int $count): string {
		$block = '';
		for ($i = 0; $i < 256; $i++) {
			$block .= hash('sha256', (string)$i, true);
		}
		$text = substr(str_repeat(base64_encode($block), 550), 0, 5900000);
		$bytes = OoxmlFixture::pptx(array_fill(0, $count, [OoxmlFixture::shape('', 'payload', 'needle'), OoxmlFixture::shape('', 'payload', 'needle')]));
		$archive = tempnam(sys_get_temp_dir(), 'of3-large-archive');
		$slide = tempnam(sys_get_temp_dir(), 'of3-large-slide');
		$notes = tempnam(sys_get_temp_dir(), 'of3-large-notes');
		try {
			file_put_contents($archive, $bytes);
			$zip = new ZipArchive();
			self::assertTrue($zip->open($archive));
			$slideTemplate = $zip->getFromName('ppt/slides/slide1.xml');
			$notesTemplate = $zip->getFromName('ppt/notesSlides/notesSlide1.xml');
			file_put_contents($slide, str_replace('payload', $text, $slideTemplate));
			file_put_contents($notes, str_replace('payload', $text, $notesTemplate));
			unset($text);
			for ($i = 1; $i <= $count; $i++) {
				self::assertTrue($zip->addFile($slide, "ppt/slides/slide$i.xml"));
				self::assertTrue($zip->addFile($notes, "ppt/notesSlides/notesSlide$i.xml"));
			}
			self::assertTrue($zip->close());
			return file_get_contents($archive);
		} finally {
			unlink($slide);
			unlink($notes);
			unlink($archive);
		}
	}

	/** @param int $count slides to search @return string deck with the match on the last slide */
	private function deck(int $count): string {
		$shapes = '';
		for ($shape = 1; $shape <= 10; $shape++) {
			$paragraph = str_repeat('<a:r><a:t>' . str_repeat('Slide text ', 4) . '</a:t></a:r>', 38);
			$shapes .= '<p:sp><p:nvSpPr><p:cNvPr id="' . $shape . '" name="Body"/></p:nvSpPr>'
				. '<p:txBody><a:p>' . $paragraph . '</a:p></p:txBody></p:sp>';
		}
		$slides = array_fill(0, $count, [$shapes, null]);
		$slides[$count - 1][0] .= OoxmlFixture::shape('', 'needle');
		return OoxmlFixture::pptx($slides);
	}

	/** @param int $size fixture size @param string $mode XML topology @return string presentation bytes */
	private function part(int $size, string $mode): string {
		$body = '<p:sp><p:nvSpPr><p:cNvPr id="1" name="s"/></p:nvSpPr><p:txBody><a:p>';
		$body .= in_array($mode, ['text', 'matches'], true) ? '<a:r><a:t>' . str_repeat('x', $size) . '</a:t></a:r>'
			: str_repeat(match ($mode) {
				'pi', 'notes' => '<?a?>b',
				'comment' => '<!---->b',
				'empty-runs' => '<a:r><a:t/></a:r>',
				default => '<a:r><a:rPr b="1"/><a:t>abc</a:t></a:r>',
			}, $size);
		$body .= $mode === 'mixed' ? '<a:r><a:t>' . str_repeat('x', 3000000) . '</a:t></a:r>' : '';
		$body .= $mode === 'matches' ? str_repeat('<a:r><a:t>needle</a:t></a:r>', 99) : '';
		$body .= '<a:r><a:t>needle</a:t></a:r></a:p></p:txBody></p:sp>';
		$notes = $mode === 'notes' ? str_replace('needle', 'notes', $body) : null;
		return OoxmlFixture::pptx([[$body, $notes]]);
	}
})->probe();
