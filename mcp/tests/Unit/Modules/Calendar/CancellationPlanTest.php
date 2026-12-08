<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Presentation\{CalendarTimingFormatter, CancellationPlan, CancelOccurrenceMessages};
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Cancellation consequences remain distinct list items and empty imported labels use existing localized fallbacks. */
final class CancellationPlanTest extends TestCase {
	/** @return void No process-wide translator survives this case. */
	protected function tearDown(): void { Translator::reset(); }

	/** @return void REQUEST and shared-calendar warnings cannot become Markdown continuation text of the date item. */
	public function testConsequencesInvitationsAndSharedWarningsHaveTheirOwnItems(): void {
		Translator::reset();
		$plan = self::plan();
		$plan['scheduling']['message'] = CancelOccurrenceMessages::scheduling('cancelled-override', true);
		$plan['shared'] = [['message' => 'This calendar belongs to Bob.']];
		$text = CancellationPlan::render($plan, new CalendarTimingFormatter(false), 'en');
		self::assertIsString($text);
		self::assertStringContainsString("\n- Consequence: " . CancelOccurrenceMessages::consequence(), $text);
		self::assertStringContainsString("\n- Invitations: " . $plan['scheduling']['message'], $text);
		self::assertStringContainsString("\n- This calendar belongs to Bob.", $text);
		foreach (array_slice(explode("\n", $text), 1) as $line) {
			self::assertStringStartsWith('- ', $line, 'Each consequence needs its own Markdown list item');
		}
	}

	/** @return iterable<string, array{string, string}> The existing four languages and independently empty calendar/title labels. */
	public static function emptyLabels(): iterable {
		foreach (['en', 'pt_BR', 'es', 'de'] as $language) {
			foreach (['title', 'calendar', 'both'] as $empty) { yield $language . '/' . $empty => [$language, $empty]; }
		}
	}

	/** @param string $language Request language. @param string $empty Missing fields. @return void An absent SUMMARY or calendar display name still produces a readable, translated heading. */
	#[DataProvider('emptyLabels')]
	public function testEmptyLabelsUseTheExistingTranslatedFallbacks(string $language, string $empty): void {
		if ($language === 'en') { Translator::reset(); } else { Translator::use(new JsonL10n($language)); }
		$plan = self::plan();
		if ($empty !== 'calendar') { unset($plan['before']['summary']); }
		if ($empty !== 'title') { $plan['calendar']['name'] = ''; }
		$text = CancellationPlan::render($plan, new CalendarTimingFormatter(false), $language);
		self::assertIsString($text);
		self::assertStringStartsWith(Translator::t('Cancel one occurrence in *%s*: **%s**', [
			$empty === 'title' ? 'Team' : Translator::t('unnamed calendar'),
			$empty === 'calendar' ? 'Meeting' : Translator::t('(no title)'),
		]), $text);
	}

	/** @return array<string, mixed> Real cancellation plan fields, without storage or a write dependency. */
	private static function plan(): array {
		return ['calendar' => ['name' => 'Team'], 'before' => ['summary' => 'Meeting', 'start' => '2026-10-02T12:00:00Z',
			'end' => '2026-10-02T13:00:00Z', 'allDay' => false, 'timeZone' => 'UTC'], 'timezone' => 'UTC',
			'recurrenceId' => '2026-10-02T12:00:00Z', 'cancellation' => ['scope' => 'occurrence'],
			'scheduling' => ['message' => 'No invitation was requested.'], 'shared' => []];
	}
}
