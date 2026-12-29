<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Tools\Results;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use PHPUnit\Framework\TestCase;

/** After a write, a refusal keeps its message and stops meaning that nothing was written. */
final class UncertainWriteFailureTest extends TestCase {
	public function testARefusalAfterAWriteBecomesUncertainWithTheSameMessage(): void {
		$refusal = new ToolFailure('Not found.', 404);
		try {
			UncertainWriteFailure::after(static fn () => throw $refusal);
			self::fail('the refusal was lost');
		} catch (UncertainWriteFailure $failure) {
			self::assertSame(['Not found.', 404, $refusal], [$failure->getMessage(), $failure->getCode(), $failure->getPrevious()]);
		}
	}

	public function testAnythingElsePassesUntouched(): void {
		self::assertSame(7, UncertainWriteFailure::after(static fn (): int => 7));
		foreach ([new UncertainWriteFailure('Check it.'), new \RuntimeException('x')] as $thrown) {
			try {
				UncertainWriteFailure::after(static fn () => throw $thrown);
				self::fail('the failure was lost');
			} catch (\Throwable $caught) {
				self::assertSame($thrown, $caught);
			}
		}
	}
}
