<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite;
use OCA\Mcp\Modules\Calendar\Composing\EventAvailability;

/** Projects an explicit availability edit from the admitted proposal into the confirmation. */
final class EventAvailabilityPlan {
	/**
	 * @param PreparedCalendarWrite $prepared Proposed native write, with the admitted event and original components.
	 * @param array<string, mixed> $arguments Validated tool inputs.
	 * @return array{availabilityChange?: array{before: 'busy'|'free'|null, after: 'busy'|'free', overridesAffected: int|null}} Availability delta when it has an effect.
	 */
	public static function extend(PreparedCalendarWrite $prepared, array $arguments): array {
		if (!array_key_exists('availability', $arguments)) {
			return [];
		}
		$stored = $prepared->split?->migratedSeries ?? $prepared->before?->vcalendar;
		$original = $prepared->occurrence?->before ?? ($stored === null ? null : RecurrencePlan::master($stored));
		$before = $original === null ? null : EventAvailability::read($original);
		$after = $arguments['availability'];
		$count = null;
		if ($stored !== null && $original !== null && $prepared->occurrence === null
			&& ($prepared->split !== null || $prepared->before?->recurring())) {
			$count = EventAvailability::affectedOverrides($stored, $original, $after);
		}
		return $before === $after && ($count ?? 0) === 0 ? [] : [
			'availabilityChange' => ['before' => $before, 'after' => $after, 'overridesAffected' => $count],
		];
	}

	/**
	 * @param array<string, mixed> $plan Structured Calendar confirmation payload.
	 * @return list<string> Localized availability lines when the proposal changes availability.
	 */
	public static function lines(array $plan): array {
		$change = $plan['availabilityChange'] ?? null;
		if (!is_array($change)) {
			return [];
		}
		$before = $change['before'];
		$after = $change['after'];
		$lines = [$before === null || $before === $after
			? Translator::t('- Availability: %s', [self::label($after)])
			: Translator::t('- Availability: %s → %s', [self::label($before), self::label($after)])];
		if ($change['overridesAffected'] !== null) {
			$lines[] = Translator::t('- Occurrence overrides affected: %s', [(string)$change['overridesAffected']]);
		}
		return $lines;
	}

	/** @param 'busy'|'free' $availability Public value. @return string Localized value for a human confirmation. */
	private static function label(string $availability): string {
		return $availability === 'free' ? Translator::t('Free') : Translator::t('Busy');
	}
}
