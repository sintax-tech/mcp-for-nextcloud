<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office;

use OCA\Mcp\Modules\Files\Office\OfficeLimits;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;

/**
 * Rewriting a package copies its unchanged parts inside the archive and holds only the changed ones as PHP strings:
 * a package of about 90 MiB uncompressed, one small part edited, is rewritten by a PHP of its own with a 64 MB memory
 * limit, and every unchanged part comes back byte for byte.
 */
final class OfficeRewriteMemoryTest extends TestCase {
	/** Five media parts of 18 MiB each (compressible about tenfold, within the ratio ceiling) and a small document. */
	public function testRewriteDoesNotMaterializeTheUnchangedParts(): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'big');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		foreach (OoxmlFixture::docxParts() as $name => $content) {
			$zip->addFromString($name, $content);
		}
		$total = 0;
		for ($i = 1; $i <= 5; $i++) {
			$media = '';
			while (strlen($media) < 18 * 1024 * 1024) {
				$media .= bin2hex(random_bytes(4)) . str_repeat('m', 56);
			}
			$total += strlen($media);
			$zip->addFromString('word/media/big' . $i . '.bin', $media);
			unset($media);
		}
		$zip->close();
		self::assertGreaterThanOrEqual(90 * 1024 * 1024, $total);
		self::assertLessThan(OfficeLimits::MAX_TOTAL_BYTES, $total);
		$script = '<?php require ' . var_export(dirname(__DIR__, 4) . '/bootstrap.php', true) . ';'
			. ' $bytes = (string)file_get_contents($argv[1]); $before = \\OCA\\Mcp\\Tests\\Unit\\Modules\\Files\\Office\\ProcessMemory::peak();'
			. ' $temp = new class implements \\OCP\\ITempManager { public function getTemporaryFile($postFix = ""): string|false { return tempnam(sys_get_temp_dir(), "x"); }'
			. ' public function getTemporaryFolder($postFix = ""): string|false { return false; } public function clean(): void {} public function cleanOld(): void {} public function getTempBaseDir(): string { return sys_get_temp_dir(); } };'
			. ' $packages = new \\OCA\\Mcp\\Modules\\Files\\Office\\OfficePackages($temp); $package = $packages->open($bytes);'
			. ' $new = $packages->rewrite($package, ["word/document.xml" => str_replace("Olá", "Olá mundo", $package->part("word/document.xml"))]);'
			. ' $package->close(); file_put_contents($argv[2], $new);'
			. ' echo "rewritten peak=" . intdiv(memory_get_peak_usage(true), 1048576) . " rss+" . intdiv(max(0, \\OCA\\Mcp\\Tests\\Unit\\Modules\\Files\\Office\\ProcessMemory::peak() - $before), 1048576);';
		$runner = (string)tempnam(sys_get_temp_dir(), 'rwrun');
		$out = (string)tempnam(sys_get_temp_dir(), 'rwout');
		file_put_contents($runner, $script);
		try {
			exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=64M ' . escapeshellarg($runner) . ' ' . escapeshellarg($path) . ' ' . escapeshellarg($out) . ' 2>&1', $output, $status);
			$printed = implode("\n", $output);
			self::assertSame(0, $status, $printed);
			self::assertMatchesRegularExpression('/^rewritten peak=(\d+) rss\+(\d+)$/', $printed);
			self::assertLessThan(48, (int)explode('=', explode(' ', $printed)[1])[1], 'PHP peak in MiB: ' . $printed);
			self::assertLessThan(64, (int)substr($printed, (int)strpos($printed, 'rss+') + 4), 'RSS growth in MiB, the result check included: ' . $printed);
			$this->assertSameParts($path, $out);
		} finally {
			unlink($path);
			unlink($runner);
			unlink($out);
		}
	}

	/**
	 * The result must open again under the same ceilings: an edit that takes the package past the total, a changed part
	 * past the part ceiling, or one compressed past the ratio ceiling is refused before any byte is returned.
	 */
	public function testRewriteRefusesAResultThatWouldNotOpen(): void {
		$parts = OoxmlFixture::docxParts();
		$room = OfficeLimits::MAX_TOTAL_BYTES - array_sum(array_map('strlen', $parts)) - 1000;
		for ($i = 1; $room > 0; $i++) {
			$media = '';
			while (strlen($media) < min($room, OfficeLimits::MAX_PART_BYTES - 64)) {
				$media .= bin2hex(random_bytes(4)) . str_repeat('m', 56);
			}
			$media = substr($media, 0, min($room, OfficeLimits::MAX_PART_BYTES - 64));
			$parts['word/media/big' . $i . '.bin'] = $media;
			$room -= strlen($media);
		}
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn () => tempnam(sys_get_temp_dir(), 'rw'));
		$packages = new OfficePackages($temp);
		$package = $packages->open(OoxmlFixture::zip($parts));
		$document = $package->part('word/document.xml');
		try {
			self::assertNotSame('', $packages->rewrite($package, ['word/document.xml' => str_replace('Olá', 'Olá mundo', $document)]), 'within the total');
			foreach (['total' => ['word/document.xml' => str_replace('Olá', 'Olá ' . str_repeat('x', 7201), $document)],
				'part' => ['word/media/big1.bin' => str_repeat('a', OfficeLimits::MAX_PART_BYTES + 1)],
				'ratio' => ['word/document.xml' => str_replace('Olá', str_repeat('0', 2 * 1024 * 1024), $document)]] as $case => $changes) {
				try {
					$packages->rewrite($package, $changes);
					self::fail($case . ': rewritten');
				} catch (OfficeRefusal $refusal) {
					self::assertSame(OfficeRefusal::TOO_LARGE, $refusal->reason, $case);
				}
			}
		} finally {
			$package->close();
		}
	}

	/**
	 * @param string $original the original package
	 * @param string $rewritten the rewritten one: same names in the same order, only the document changed
	 */
	private function assertSameParts(string $original, string $rewritten): void {
		$before = new \ZipArchive();
		$after = new \ZipArchive();
		self::assertTrue($before->open($original) === true && $after->open($rewritten) === true);
		self::assertSame($before->numFiles, $after->numFiles);
		for ($i = 0; $i < $before->numFiles; $i++) {
			$name = (string)$before->getNameIndex($i);
			self::assertSame($name, $after->getNameIndex($i));
			if ($name === 'word/document.xml') {
				self::assertStringContainsString('Olá mundo', (string)$after->getFromIndex($i));
			} else {
				self::assertSame($before->statIndex($i)['crc'], $after->statIndex($i)['crc'], $name);
				self::assertSame($before->statIndex($i)['size'], $after->statIndex($i)['size'], $name);
			}
		}
		$before->close();
		$after->close();
	}
}
