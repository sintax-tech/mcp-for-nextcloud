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

/** Selected-instance scope and human-readable identity, separate from the whole-series preview and its samples. */
final class OccurrencePlan {
	/** Static projection only. */
	private function __construct() {}

	/** @param PreparedCalendarWrite $prepared In-memory selected-instance proposal. @return array<string, mixed> No additional data on existing whole-event operations. */
	public static function extend(PreparedCalendarWrite $prepared): array {
		$selected = $prepared->occurrence;
		if ($selected === null) { return []; }
		$master = $prepared->before?->master();
		return ['recurrenceId' => $selected->id->value(), 'occurrenceChange' => ['scope' => 'occurrence',
			'originalStart' => $selected->id->value(), 'recurrence' => $master === null ? null : RecurrencePlan::stored($master)]]
			+ ($selected->participation === null ? [] : ['participationStatusChange' => $selected->participation]);
	}

	/** @param PreparedCalendarWrite $prepared Selected proposal. @param bool $notify Native scheduling opt-in. @return string|null Own-reply consequence, or no change to the existing whole-event message. */
	public static function replyNote(PreparedCalendarWrite $prepared, bool $notify): ?string {
		return $prepared->occurrence?->participation === null ? null : ($notify ? OccurrenceMessages::previewReply() : OccurrenceMessages::replySuppressed());
	}

	/** @param array<string, mixed> $plan Selected before/after review payload. @return list<string> Original identity and own status when this is an occurrence edit. */
	public static function lines(array $plan): array {
		if (!isset($plan['recurrenceId'])) { return []; }
		$lines = [Translator::t('- Original occurrence selected: %s', [PlanText::inline((string)$plan['recurrenceId'], 128)])];
		$participation = $plan['participationStatusChange'] ?? null;
		if (is_array($participation)) {
			$lines[] = Translator::t('- Your participation status: %s → %s', [
				PlanText::inline((string)$participation['before'], 40), PlanText::inline((string)$participation['after'], 40),
			]);
		}
		return $lines;
	}
}
