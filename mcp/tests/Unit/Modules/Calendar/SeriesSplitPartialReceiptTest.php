<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use PHPUnit\Framework\Attributes\DataProvider;

/** The partial message distinguishes untruncated overlap from an accepted but unverified truncation. */
final class SeriesSplitPartialReceiptTest extends SeriesSplitWriteCase {
	/** @return iterable<string, array{string, string, string}> Native state and independently required consequence. */
	public static function states(): iterable {
		yield 'new read failed' => ['en', 'new-read', 'The new series was accepted, but its contents could not be verified.'];
		yield 'old ETag conflict' => ['en', 'etag', 'The MCP did not shorten the original series'];
		yield 'old read failed' => ['en', 'old-read', 'The shortened original series was accepted, but its readback could not be verified.'];
		foreach (['pt_BR' => 'duplicadas', 'es' => 'duplicadas', 'de' => 'doppelt'] as $lang => $meaning) {
			yield $lang . ' overlap' => [$lang, 'etag', $meaning];
		}
	}

	/** @param string $language Account language. @param string $state Native boundary. @param string $meaning Consequence that cannot be replaced by a generic partial. @return void The receipt identifies the visible surviving series and gives state-specific review advice. */
	#[DataProvider('states')]
	public function testMessageDescribesTheObservedStages(string $language, string $state, string $meaning): void {
		if ($state === 'new-read') { $this->readFaults['new-split.ics'] = 'throw'; }
		elseif ($state === 'old-read') { $this->readFaults['split.ics'] = 'throw'; }
		else { $this->beforeUpdate = function (): void { $this->store->applyUpdate(1, 'split.ics', str_replace('Weekly', 'Concurrent', $this->original->vcalendar->serialize())); }; }
		Translator::use(new JsonL10n($language));
		try {
			$item = self::splitResult($this->runSplit()); $receipt = $item['splitReceipt'];
			self::assertSame('partial', $receipt['status']); self::assertFalse($receipt['detailsOmitted']);
			self::assertStringContainsString($meaning, $receipt['message']);
			self::assertStringContainsString('new-split', $receipt['message']);
			self::assertSame($state === 'old-read' ? 'accepted' : ($state === 'etag' ? 'rejected' : 'notAttempted'), $receipt['oldSeries']['write']);
		} finally { Translator::reset(); }
	}

	/** @return void Even a helpful partial message must not interpolate a UID after authority is lost. */
	public function testHiddenPartialMessageContainsNoReference(): void {
		$this->afterNewRead = function (): void { $this->protected = true; };
		$item = self::splitResult($this->runSplit());
		self::assertTrue($item['splitReceipt']['detailsOmitted']);
		self::assertStringNotContainsString('new-split', $item['splitReceipt']['message']);
		self::assertArrayNotHasKey('split', $item);
	}
}
