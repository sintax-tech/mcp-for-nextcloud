<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\L10n\Translator;

/** Source texts for editing one original occurrence; translations are added in the reserved-file window. */
final class OccurrenceMessages {
	/** Fixed English selector description, following the schema convention. */
	public const SELECTOR = 'Original start of one occurrence to change, not its current moved start: YYYY-MM-DD for an all-day series or an ISO instant with Z/offset for a timed series. Needs calendar.edit, calendar.recurrence and calendar.occurrence.edit. The UID and the rest of the series stay unchanged; do not combine with recurrence.';

	/** Static source texts only. */
	private function __construct() {}

	/** @return string Refusal before changing either a component or its series. */
	public static function seriesArguments(): string {
		return Translator::t('The recurrence argument changes the whole series and cannot be combined with recurrenceId.');
	}

	/** @param string $status Applied, partial or uncertain readback. @return string Honest single-attempt result, without claiming invitation delivery. */
	public static function receipt(string $status): string {
		return match ($status) {
			'applied' => Translator::t('The occurrence change was verified by reading the series back.'),
			'partial' => Translator::t('The occurrence was written, but its readback differs from the requested change. Do not repeat the write automatically.'),
			default => Translator::t('The result of the occurrence write could not be verified. Read the series before deciding what to do; do not repeat the write automatically.'),
		};
	}
}
