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
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'of3-rss'));
		$packages = new OfficePackages($temp);
		$bytes = $mode === 'deck' ? $this->deck($size) : $this->part($size, $mode);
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
		try {
			$result = (new PptxDocument($packages))->prepare($bytes, 'needle', $mode === 'matches' ? str_repeat('y', 65536) : 'new', null, $mode === 'matches' ? 1 : null, $mode === 'notes', 50000000);
			if ($mode === 'deck') {
				self::assertSame($size, $result['selected']['slide']);
				self::assertSame('new', $result['expectedParagraph']);
			}
			echo "accepted\n";
		} catch (ToolFailure $e) {
			echo 'refused: ' . $e->getMessage() . "\n";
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
				default => '<a:r><a:rPr b="1"/><a:t>abc</a:t></a:r>',
			}, $size);
		$body .= $mode === 'mixed' ? '<a:r><a:t>' . str_repeat('x', 3000000) . '</a:t></a:r>' : '';
		$body .= $mode === 'matches' ? str_repeat('<a:r><a:t>needle</a:t></a:r>', 99) : '';
		$body .= '<a:r><a:t>needle</a:t></a:r></a:p></p:txBody></p:sp>';
		$notes = $mode === 'notes' ? str_replace('needle', 'notes', $body) : null;
		return OoxmlFixture::pptx([[$body, $notes]]);
	}
})->probe();
