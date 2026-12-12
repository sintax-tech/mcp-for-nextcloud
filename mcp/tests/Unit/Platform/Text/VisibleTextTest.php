<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Platform\Text;

use OCA\Mcp\Platform\Text\VisibleText;
use PHPUnit\Framework\TestCase;

final class VisibleTextTest extends TestCase {
	public function testMultilineNormalizesCrLfAndStandaloneCrBeforeMarkingControls(): void {
		$text = "first\r\nsecond\rthird\rwithin a line\twith tabs\u{200B}\u{E0041}\x07\r\nlast";
		self::assertSame("first\nsecond\nthird\nwithin a line\twith tabs�\nlast",
			VisibleText::markControls($text, multiline: true, replacements: $replacements));
		self::assertSame(1, $replacements);
	}

	public function testSingleLineMarksBothKindsOfNewline(): void {
		self::assertSame('first�second�third', VisibleText::markControls("first\r\nsecond\rthird"));
	}

	public function testLongInteriorRunDoesNotPreventFindingTheLabelEnd(): void {
		$label = 'A' . str_repeat("\u{200B}", 100_000) . 'B';
		self::assertSame($label, VisibleText::trimLabelEnd($label . "\u{E0041}\u{200B} "));
	}
}
