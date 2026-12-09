<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Pptx;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Measures native libxml RSS in an isolated process, rather than relying on PHP's incomplete allocator counter. */
final class PptxMemoryTest extends TestCase {
	/** @return iterable<string,array{int,string,bool}> dense nodes, large text and refusal above the editing budget */
	public static function cases(): iterable {
		yield 'dense accepted' => [40000, 'runs', true];
		yield 'large text accepted' => [6200000, 'text', true];
		yield 'mixed accepted' => [20000, 'mixed', true];
		yield 'maximum match contexts' => [6100000, 'matches', true];
		yield 'processing instructions accepted' => [998, 'pi', true];
		yield 'processing instructions refused' => [1001, 'pi', false];
		yield 'comments accepted' => [998, 'comment', true];
		yield 'comments refused' => [1001, 'comment', false];
		yield 'combined slide and notes accepted' => [500, 'notes', true];
		yield 'slide and notes near shared markup limit accepted' => [998, 'notes', true];
		yield '300 slides searched without a slide filter' => [300, 'deck', true];
		yield 'repeated slide references refused' => [64, 'repeated-reference', false];
		yield 'two large parts edited' => [1, 'large-pair', true];
		yield 'total weighted work across dense parts refused' => [9, 'dense-parts', false];
		yield '16 large parts refused' => [8, 'large-parts', false];
		yield 'dense refused' => [42000, 'runs', false];
		yield 'oversized text refused' => [19000000, 'text', false];
	}

	/** @return iterable<string,array{int,string,bool,3?:string,4?:int}> media-heavy archives and their XML profiles */
	public static function mediaCases(): iterable {
		foreach (['incompressible', 'compressible'] as $media) {
			yield "$media media and oversized text" => [6200000, $media, false];
			yield "$media media and an editable slide" => [2750000, $media, true];
		}
		yield 'incompressible media and 54000 empty runs' => [54000, 'incompressible', true, 'empty-runs', 18200000];
		yield 'incompressible media and dense runs' => [21000, 'incompressible', true, 'runs', 18200000];
	}

	#[DataProvider('mediaCases')]
	public function testNativeMemoryWithMedia(int $size, string $media, bool $accepted, string $xmlMode = 'text', int $archiveBytes = 20 * 1024 * 1024): void {
		$path = tempnam(sys_get_temp_dir(), 'of3-rss-media');
		try {
			$this->generate([(string)$size, 'generate-' . $media, $path, $xmlMode, (string)$archiveBytes]);
			clearstatcache(true, $path);
			self::assertGreaterThan($archiveBytes - 8192, filesize($path));
			self::assertLessThan($archiveBytes, filesize($path));
			$this->assertMemoryCeiling($accepted ? 'accepted' :
				'refused: Slide 1 exceeds the safe XML limit for this file size. Specify a slide to narrow the search.',
				['0', 'media', $path]);
		} finally {
			unlink($path);
		}
	}

	/** @param int $size fixture size @param string $mode fixture topology @param bool $accepted expected admission @return void */
	#[DataProvider('cases')]
	public function testNativeMemoryCeiling(int $size, string $mode, bool $accepted): void {
		$answer = $accepted ? 'accepted' : 'refused: ' . match ($mode) {
			'repeated-reference' => 'This presentation has an unexpected slide structure and cannot be edited.',
			'dense-parts', 'large-parts' => 'The total XML search budget was exceeded. Specify a slide to narrow the search.',
			default => 'Slide 1 exceeds the safe XML limit. Specify another slide to narrow the search.',
		};
		$path = tempnam(sys_get_temp_dir(), 'of3-rss');
		try {
			$this->generate([(string)$size, 'generate', $path, $mode]);
			$this->assertMemoryCeiling($answer, [(string)$size, $mode, $path]);
		} finally {
			unlink($path);
		}
	}

	/** @param list<string> $args fixture arguments @return void Prepares the archive in a separate process. */
	private function generate(array $args): void {
		$process = proc_open([PHP_BINARY, __DIR__ . '/PptxMemoryFixture.php', ...$args], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
		self::assertIsResource($process);
		$output = stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		self::assertSame(0, proc_close($process), $output);
	}

	/** @param list<string> $args worker arguments */
	private function assertMemoryCeiling(string $answer, array $args): void {
		if (!is_executable('/usr/bin/time')) { self::markTestSkipped('RSS requires the system time utility.'); }
		$process = proc_open(['/usr/bin/time', PHP_OS_FAMILY === 'Darwin' ? '-l' : '-v', PHP_BINARY,
			__DIR__ . '/PptxMemoryFixture.php', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		self::assertIsResource($process);
		$output = stream_get_contents($pipes[1]); fclose($pipes[1]);
		$timing = stream_get_contents($pipes[2]); fclose($pipes[2]);
		self::assertSame(0, proc_close($process), $output . $timing);
		$pattern = PHP_OS_FAMILY === 'Darwin' ? '/(\d+)\s+maximum resident set size/' : '/Maximum resident set size \(kbytes\):\s*(\d+)/';
		self::assertSame(1, preg_match($pattern, $timing, $match), $timing);
		$rss = (int)$match[1] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024);
		self::assertLessThanOrEqual(120 * 1024 * 1024, $rss, 'Native RSS: ' . $rss . "\n" . $timing);
		self::assertSame($answer, trim($output));
	}
}
