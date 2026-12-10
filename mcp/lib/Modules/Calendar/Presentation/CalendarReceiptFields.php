<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\L10n\Translator;

/** Presents the dates and fields contained in a Calendar write receipt. */
final class CalendarReceiptFields {
	/**
	 * @param array<string, mixed> $receipt decoded write receipt as returned by the module
	 * @return list<array{label:string, text:string}> localized labels and Markdown-safe values
	 */
	public static function render(array $receipt): array {
		$zone = is_string($receipt['timeZone'] ?? null) && $receipt['timeZone'] !== '' ? $receipt['timeZone'] : 'UTC';
		$when = (new CalendarTimingFormatter())->format($receipt['start'] ?? null, $receipt['end'] ?? null,
			($receipt['allDay'] ?? false) === true, $zone, null, Translator::locale());
		return $when === null ? [] : [['label' => Translator::t('When'), 'text' => $when]];
	}
}
