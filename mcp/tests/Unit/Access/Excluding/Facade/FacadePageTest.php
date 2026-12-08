<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Facade;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Facade\FacadePage;
use PHPUnit\Framework\TestCase;

/** Pagination consumes one already globally ordered snapshot, never a page from each provider. */
final class FacadePageTest extends TestCase {
	/** @return void The second page starts at global item 51 and retains the common revision. */
	public function testOneGlobalPageDoesNotRestartAtFamilyBoundaries(): void {
		$items = array_map(static fn (int $i): array => ['id' => 'opaque-' . $i], range(1, 75));
		$view = ['revision' => '7', 'marks' => $items];
		$first = FacadePage::project($view, 'marks', 1);
		$second = FacadePage::project($view, 'marks', 2);
		self::assertCount(50, $first['items']);
		self::assertTrue($first['hasMore']);
		self::assertSame('opaque-51', $second['items'][0]['id']);
		self::assertCount(25, $second['items']);
		self::assertSame('7', $second['revision']);
		self::assertSame(50, $second['pageSize']);
		self::assertFalse($second['hasMore']);
	}

	/** @return void Invalid pages are refused, never clipped into a valid or empty page. */
	public function testPageBoundsAreStrict(): void {
		$refused = 0;
		foreach ([0, -1, 10001] as $page) {
			try { FacadePage::validate($page); self::fail('Invalid page accepted'); }
			catch (InvalidArgumentException) { $refused++; }
		}
		self::assertSame(3, $refused);
	}
}
