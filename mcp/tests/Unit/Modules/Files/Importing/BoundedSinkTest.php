<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use OCA\Mcp\Modules\Files\Integration\BoundedSink;
use PHPUnit\Framework\TestCase;

/**
 * The download sink accepts bytes up to its limit and refuses the chunk that would pass it by writing nothing, which
 * is what makes cURL stop the transfer; what it accepted is hashed on the way in and kept out of memory past a small
 * buffer, and it is never readable as text.
 */
final class BoundedSinkTest extends TestCase {
	/** @return void bytes up to the limit are accepted, counted and hashed; the stream handed over is rewound */
	public function testAcceptsUpToTheLimit(): void {
		$sink = new BoundedSink(10);
		self::assertSame(4, $sink->write('abcd'));
		self::assertSame(6, $sink->write('efghij'));
		self::assertFalse($sink->exceeded());
		self::assertSame(10, $sink->written());
		self::assertSame(hash('sha256', 'abcdefghij'), $sink->sha256());
		$stream = $sink->release();
		self::assertSame('abcdefghij', stream_get_contents($stream));
		fclose($stream);
	}

	/** @return void the chunk that would pass the limit writes nothing, and every later chunk writes nothing either */
	public function testTheChunkPastTheLimitIsRefusedAndStopsTheTransfer(): void {
		$sink = new BoundedSink(10);
		self::assertSame(8, $sink->write('12345678'));
		self::assertSame(0, $sink->write('9ab'));
		self::assertTrue($sink->exceeded());
		self::assertSame(0, $sink->write('c'));
		self::assertSame(8, $sink->written());
		self::assertFalse($sink->isWritable());
		$sink->close();
	}

	/** @return void a large accepted body spills to a temporary file instead of staying in memory */
	public function testLargeBodyIsNotHeldInMemory(): void {
		$chunk = str_repeat('x', 64 * 1024);
		$sink = new BoundedSink(16 * 1024 * 1024);
		$before = memory_get_usage();
		for ($i = 0; $i < 128; $i++) {
			self::assertSame(strlen($chunk), $sink->write($chunk));
		}
		self::assertLessThan(2 * 1024 * 1024, memory_get_usage() - $before, '8 MiB written must not be held in memory');
		self::assertSame(8 * 1024 * 1024, $sink->written());
		$sink->close();
	}

	/** @return void the sink is never read as text, so nothing can print the bytes through it */
	public function testNeverReadable(): void {
		$sink = new BoundedSink(10);
		$sink->write('secret');
		self::assertFalse($sink->isReadable());
		self::assertSame('', (string)$sink);
		$this->expectException(\RuntimeException::class);
		$sink->getContents();
	}
}
