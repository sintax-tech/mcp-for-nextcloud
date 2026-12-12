<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Extraction;

use OCA\Mcp\Modules\Files\Extraction\TextNeutralizer;
use PHPUnit\Framework\TestCase;

/** The strict cleanup used by callers that request plain text without control characters. */
final class TextNeutralizerTest extends TestCase {
	/** Every bidi control and every control character goes; tab, line feed and ordinary text stay. */
	public function testBidiAndControlsGoTabAndLineFeedStay(): void {
		$bidi = "\u{202A}\u{202B}\u{202C}\u{202D}\u{202E}\u{2066}\u{2067}\u{2068}\u{2069}\u{200E}\u{200F}\u{061C}";
		self::assertSame("ab\tc\nd e", TextNeutralizer::clean("a{$bidi}b\tc\r\nd\x00\x07\x7F\u{0085}\u{009F} e"));
		self::assertSame("Olá \u{1F600} عربي", TextNeutralizer::clean("Olá \u{1F600} عربي"), 'letters of any script and emoji stay');
	}

	/** Carriage returns and form feeds become line feeds, so no line structure is lost. */
	public function testCarriageReturnsAndFormFeedsBecomeLineFeeds(): void {
		self::assertSame("a\nb\nc\nd", TextNeutralizer::clean("a\r\nb\rc\x0Cd"));
	}

}
