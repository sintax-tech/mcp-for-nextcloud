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
		yield 'processing instructions accepted' => [88000, 'pi', true];
		yield 'processing instructions refused' => [160000, 'pi', false];
		yield 'comments accepted' => [86000, 'comment', true];
		yield 'comments refused' => [150000, 'comment', false];
		yield 'combined slide and notes accepted' => [44000, 'notes', true];
		yield 'individually bounded slide and notes accepted' => [82500, 'notes', true];
		yield '300 slides searched without a slide filter' => [300, 'deck', true];
		yield 'repeated slide references refused' => [64, 'repeated-reference', false];
		yield 'two large parts edited' => [1, 'large-pair', true];
		yield 'total weighted work across dense parts refused' => [9, 'dense-parts', false];
		yield '16 large parts refused' => [8, 'large-parts', false];
		yield 'dense refused' => [42000, 'runs', false];
		yield 'oversized text refused' => [19000000, 'text', false];
	}

	/** @param int $size fixture size @param string $mode fixture topology @param bool $accepted expected admission @return void */
	#[DataProvider('cases')]
	public function testNativeMemoryCeiling(int $size, string $mode, bool $accepted): void {
		if (!is_executable('/usr/bin/time')) { self::markTestSkipped('RSS requires the system time utility.'); }
		$process = proc_open(['/usr/bin/time', PHP_OS_FAMILY === 'Darwin' ? '-l' : '-v', PHP_BINARY,
			__DIR__ . '/PptxMemoryFixture.php', (string)$size, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		self::assertIsResource($process);
		$output = stream_get_contents($pipes[1]); fclose($pipes[1]);
		$timing = stream_get_contents($pipes[2]); fclose($pipes[2]);
		self::assertSame(0, proc_close($process), $output . $timing);
		$answer = $accepted ? 'accepted' : 'refused: ' . match ($mode) {
			'repeated-reference' => 'This presentation has an unexpected slide structure and cannot be edited.',
			'dense-parts' => 'The total XML search budget was exceeded. Specify a slide to narrow the search.',
			'large-parts' => 'The total XML search budget was exceeded. Specify a slide to narrow the search or search without notes.',
			default => 'Slide 1 exceeds the safe XML limit. Specify another slide to narrow the search.',
		};
		self::assertSame($answer, trim($output));
		$pattern = PHP_OS_FAMILY === 'Darwin' ? '/(\d+)\s+maximum resident set size/' : '/Maximum resident set size \(kbytes\):\s*(\d+)/';
		self::assertSame(1, preg_match($pattern, $timing, $match), $timing);
		$rss = (int)$match[1] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1024);
		self::assertLessThanOrEqual(128 * 1024 * 1024, $rss, 'Native RSS: ' . $rss . "\n" . $timing);
	}
}
