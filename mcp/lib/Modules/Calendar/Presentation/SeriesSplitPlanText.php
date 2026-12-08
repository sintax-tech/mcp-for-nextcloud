<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/**
 * The confirmation text of a split: the current series and how its repetition ends, the new series with the fields the
 * call changes, what it takes over, both invitation forecasts and the consequence of confirming. Never the text of a
 * plain update, which would hide the creation of the new series.
 */
final class SeriesSplitPlanText {
	/** Longest description, invitation list or note shown in the text. */
	private const LONG_TEXT = 300;

	/** Static presentation only. */
	private function __construct() {}

	/**
	 * @param array<string, mixed> $plan Plan of calendar_update_event with `split`.
	 * @param CalendarTimingFormatter $timing Formatter of the new series' times.
	 * @param string $locale Locale of the text.
	 * @return string|null Markdown body, or null when the plan lacks what it needs.
	 */
	public static function render(array $plan, CalendarTimingFormatter $timing, string $locale): ?string {
		$split = $plan['split'] ?? null;
		$before = $plan['before'] ?? null;
		if (!is_array($split) || !is_array($before) || !is_array($split['newSeries'] ?? null)) { return null; }
		$new = $split['newSeries'];
		$when = $timing->format($new['start'] ?? null, $new['end'] ?? null, ($new['allDay'] ?? false) === true, $new['timeZone'] ?? null, $plan['timezone'] ?? null, $locale);
		if ($when === null) { return null; }
		$name = self::text($plan['calendar']['name'] ?? null);
		$lines = [
			Translator::t('Split the series in *%s*: **%s**, from the occurrence of %s on', [
				$name !== '' ? PlanText::inline($name) : Translator::t('unnamed calendar'), self::title($before['summary'] ?? null), PlanText::inline(self::text($split['from'] ?? null))]),
			Translator::t('- Current series: keeps the occurrences before the split; repetition %s → %s', [
				self::rule($split['oldSeries']['repetitionBefore'] ?? null), self::rule($split['oldSeries']['repetitionAfter'] ?? null)]),
			Translator::t('- New series: %s, repetition %s', [$when, self::rule($new['repetition'] ?? null)]),
		];
		foreach (['summary', 'location', 'description'] as $field) {
			[$from, $to] = [self::text($before[$field] ?? null), self::text($new[$field] ?? null)];
			if ($from === $to) { continue; }
			$empty = $field === 'summary' ? Translator::t('(no title)') : Translator::t('(none)');
			$change = [$from !== '' ? PlanText::inline($from, self::LONG_TEXT) : $empty, $to !== '' ? PlanText::inline($to, self::LONG_TEXT) : $empty];
			$lines[] = match ($field) {
				'summary' => Translator::t('- Title: %s → %s', $change),
				'location' => Translator::t('- Location: %s → %s', $change),
				default => Translator::t('- Description: %s → %s', $change),
			};
		}
		$guests = array_map(static fn (mixed $guest): string => (string)preg_replace('/^mailto:/i', '', (string)$guest), (array)($new['attendees'] ?? []));
		$lines[] = Translator::t('- Participants: %s', [$guests === [] ? Translator::t('(none)') : PlanText::inline(implode(', ', $guests), self::LONG_TEXT)]);
		$migrated = (array)($split['migrated'] ?? []);
		$lines[] = Translator::t('- The new series takes over %s exceptions, %s extra dates and %s excluded dates', [
			(string)(int)($migrated['exceptions'] ?? 0), (string)(int)($migrated['additionalDates'] ?? 0), (string)(int)($migrated['exceptDates'] ?? 0)]);
		$lines[] = Translator::t('- Invitations of the new series: %s', [self::messages($split['invitations']['newSeries'] ?? [])]);
		$lines[] = Translator::t('- Invitations of the current series: %s', [self::messages($split['invitations']['oldSeries'] ?? [])]);
		$lines[] = Translator::t('- Invitations: %s', [PlanText::inline(self::text($split['invitations']['note'] ?? null), self::LONG_TEXT)]);
		$lines[] = Translator::t('- Consequence: %s', [PlanText::inline(self::text($split['writes'] ?? null), self::LONG_TEXT)]);
		return implode("\n", $lines);
	}

	/** @param mixed $messages Forecast entries. @return string Method and recipient of each, or none. */
	private static function messages(mixed $messages): string {
		$out = [];
		foreach (is_array($messages) ? $messages : [] as $message) {
			if (!is_array($message)) { continue; }
			$out[] = self::text($message['method'] ?? null) . ' ' . (string)preg_replace('/^mailto:/i', '', self::text($message['recipient'] ?? null));
		}
		return $out === [] ? Translator::t('(none)') : PlanText::inline(implode(', ', $out), self::LONG_TEXT);
	}

	/** @param mixed $rule RRULE value or null. @return string The rule, or that the series repeats by explicit dates. */
	private static function rule(mixed $rule): string {
		return is_string($rule) && $rule !== '' ? PlanText::inline($rule) : Translator::t('(explicit dates only)');
	}

	/** @param mixed $summary Title. @return string The title, or a placeholder. */
	private static function title(mixed $summary): string {
		$text = self::text($summary);
		return $text !== '' ? PlanText::inline($text) : Translator::t('(no title)');
	}

	/** @param mixed $value Plan value. @return string Trimmed text of a scalar, empty otherwise. */
	private static function text(mixed $value): string {
		return is_scalar($value) ? trim((string)$value) : '';
	}
}
