<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\SheetMemory;
use OCA\Mcp\Modules\Tables\Presentation\ImportRefusals;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** A sheet may take half of what the process has left, and no more. */
final class SheetMemoryTest extends TestCase {
	private const MEGABYTE = 1024 * 1024;

	/** @return void the limit that counts is the one PHP applies now */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testTheLimitOfTheProcessIsRead(): void {
		$before = (string)ini_get('memory_limit');
		try {
			$this->assertNotFalse(ini_set('memory_limit', '1G'));
			$free = (new SheetMemory())->free();
			$this->assertLessThan(512 * self::MEGABYTE, $free);
			$this->assertGreaterThan(256 * self::MEGABYTE, $free);
			ini_set('memory_limit', '-1');
			$this->assertSame(PHP_INT_MAX, (new SheetMemory())->free());
		} finally {
			ini_set('memory_limit', $before);
		}
	}

	/** @return void half of what is left may be used, also when nothing is */
	public function testHalfOfTheRestMayBeUsed(): void {
		$used = 28 * self::MEGABYTE;
		$memory = new SheetMemory(128 * self::MEGABYTE, static function () use (&$used): int {
			return $used;
		});
		$this->assertSame(50 * self::MEGABYTE, $memory->free());
		$used = 200 * self::MEGABYTE;
		$this->assertSame(0, $memory->free());
	}

	/** @return void two hundred full rows fit in the least memory Nextcloud runs with, and a grid at the limit does not */
	public function testAFileOfTheUsualSizeFitsInALittleMemory(): void {
		$memory = new SheetMemory(128 * self::MEGABYTE, static fn (): int => 64 * self::MEGABYTE);
		$memory->assertRoom(200 * 20, 200 * 20 * 5, self::MEGABYTE);
		$this->expectExceptionObject(new ToolFailure(ImportRefusals::memory()));
		$memory->assertRoom(50_000, 0, 0);
	}
}
