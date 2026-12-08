<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite;

/** Review-only cancellation scope, representation and native message expectation; no delivery occurs here. */
final class CancellationPlan {
	/** Static presentation only. */
	private function __construct() {}

	/** @param PreparedCalendarWrite $prepared Request-local proposal. @return array<string, mixed> Added only to this cancellation flow, never to published update/delete plans. */
	public static function extend(PreparedCalendarWrite $prepared): array {
		$change = $prepared->occurrence?->cancellation;
		return $change === null ? [] : ['cancellation' => ['scope' => 'occurrence', 'representation' => $change['mode'],
			'alreadyCancelled' => $change['mode'] === 'already-cancelled', 'seriesObjectPreserved' => true]];
	}

	/** @param PreparedCalendarWrite $prepared Current proposal. @param bool $notify Native invitation opt-in. @return string|null No-op or native scheduling expectation for cancellation; null leaves other operations unchanged. */
	public static function schedulingNote(PreparedCalendarWrite $prepared, bool $notify): ?string {
		$change = $prepared->occurrence?->cancellation;
		if ($change === null) { return null; }
		return !$notify && $change['mode'] !== 'already-cancelled' ? CalendarMessages::previewSuppressed()
			: CancelOccurrenceMessages::scheduling($change['mode'], $change['existing']);
	}

	/** @param array<string, mixed> $plan Cancellation proposal. @param CalendarTimingFormatter $timing Shared native/portable date rendering. @param string $locale Request locale. @return string|null Human review that distinguishes this instance from a whole-series deletion. */
	public static function render(array $plan, CalendarTimingFormatter $timing, string $locale): ?string {
		$before = $plan['before'] ?? null;
		if (!is_array($before) || !isset($plan['cancellation'], $plan['recurrenceId'])) { return null; }
		$when = $timing->format($before['start'] ?? null, $before['end'] ?? null, ($before['allDay'] ?? false) === true,
			$before['timeZone'] ?? null, $plan['timezone'] ?? null, $locale);
		if ($when === null) { return null; }
		$name = trim((string)($plan['calendar']['name'] ?? ''));
		$summary = trim((string)($before['summary'] ?? ''));
		$lines = [Translator::t('Cancel one occurrence in *%s*: **%s**', [
			PlanText::inline($name !== '' ? $name : Translator::t('unnamed calendar')),
			PlanText::inline($summary !== '' ? $summary : Translator::t('(no title)'))]), ...OccurrencePlan::lines($plan),
			Translator::t('- When: %s', [$when]), Translator::t('- Consequence: %s', [PlanText::inline(CancelOccurrenceMessages::consequence(), 300)])];
		$invitations = PlanText::inline((string)($plan['scheduling']['message'] ?? ''), 300);
		if ($invitations !== '') { $lines[] = Translator::t('- Invitations: %s', [$invitations]); }
		foreach ($plan['shared'] ?? [] as $shared) {
			if (is_string($shared['message'] ?? null)) { $lines[] = '- ' . PlanText::inline($shared['message']); }
		}
		return implode("\n", $lines);
	}
}
