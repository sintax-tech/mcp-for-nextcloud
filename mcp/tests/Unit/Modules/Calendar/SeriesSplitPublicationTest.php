<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Presentation\{SeriesSplitReceiptMessages, SeriesSplitSchema};
use OCA\Mcp\Modules\Calendar\Tools\UpdateEvent;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The existing update publishes a separate split selector with explicit cumulative authority and honest consequences. */
final class SeriesSplitPublicationTest extends TestCase {
	/** @return void Discovery names the original identity, exclusive selectors, four grants and two non-atomic writes. */
	public function testSelectorIsOptionalAndDoesNotRequireTheOccurrenceGrant(): void {
		$definition = UpdateEvent::definition();
		self::assertSame('calendar_update_event', $definition->name);
		self::assertSame('edit', $definition->operation);
		self::assertSame('series.split', $definition->argumentGrants['splitFrom']);
		self::assertSame('occurrence.edit', $definition->argumentGrants['recurrenceId']);
		self::assertNotContains('splitFrom', $definition->inputSchema['required']);
		$selector = ((array)$definition->inputSchema['properties'])['splitFrom'];
		self::assertSame('string', $selector['type']);
		self::assertSame(1, $selector['minLength']);
		self::assertSame(64, $selector['maxLength']);
		foreach (['original start', 'recurrenceId', 'participationStatus', 'calendar.edit', 'calendar.create', 'calendar.recurrence', 'calendar.series.split'] as $text) {
			self::assertStringContainsString($text, $selector['description']);
		}
		foreach (['two native writes', 'not atomic', 'never retried', 'not reserved', 'organizer'] as $text) {
			self::assertStringContainsString($text, $definition->description);
		}
	}

	/** @return iterable<string, array{string, string}> Human-readable outcome in each supported language. */
	public static function languages(): iterable {
		yield 'Portuguese' => ['pt_BR', 'A divisão está incompleta'];
		yield 'Spanish' => ['es', 'La división está incompleta'];
		yield 'German' => ['de', 'Die Aufteilung ist unvollständig'];
	}

	/** @param string $language Account language. @param string $meaning Partial result wording. @return void Discovery remains fixed English while every receipt source has a local translation, with no fallback. */
	#[DataProvider('languages')]
	public function testPublicationAndOutcomesAreTranslated(string $language, string $meaning): void {
		Translator::reset();
		$definition = UpdateEvent::definition();
		self::assertStringContainsString(SeriesSplitSchema::UPDATE, $definition->description);
		self::assertSame(SeriesSplitSchema::SELECTOR, ((array)$definition->inputSchema['properties'])['splitFrom']['description']);
		$sources = [SeriesSplitReceiptMessages::forecast(),
			...array_map(SeriesSplitReceiptMessages::outcome(...), ['applied', 'rejected', 'partial', 'uncertain'])];
		$l10n = new JsonL10n($language);
		foreach ($sources as $source) { self::assertNotSame($source, $l10n->t($source), $language . ': ' . $source); }
		Translator::use($l10n);
		try { self::assertStringContainsString($meaning, SeriesSplitReceiptMessages::outcome('partial')); }
		finally { Translator::reset(); }
	}
}
