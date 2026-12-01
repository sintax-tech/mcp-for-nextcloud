<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\L10n\Translator;

/** Honest split outcomes; publication and translations are composed in the reserved-file window. */
final class SeriesSplitReceiptMessages {
	/** Static source texts only. */
	private function __construct() {}

	/** @param string $status Aggregate observed result. @return string Consequence and explicit non-retry advice without native error details. */
	public static function outcome(string $status): string {
		return match ($status) {
			'applied' => Translator::t('The new series and the shortened original series were verified by reading both objects back. Email delivery is not verified.'),
			'rejected' => Translator::t('The new series was not accepted. The MCP did not attempt to change the original series.'),
			'partial' => Translator::t('The split is incomplete: the new series was accepted, but both series could not be verified. Review the calendar before choosing another action; do not repeat this write automatically.'),
			default => Translator::t('The result of a split write is uncertain. A series may already have been created or changed, and invitations may have been scheduled. Review the calendar before another action; do not repeat this write automatically.'),
		};
	}

	/** @return string The two confirmed forecasts are potential messages, not evidence of delivery. */
	public static function forecast(): string {
		return Translator::t('These are the potential invitation messages from the confirmed preparation. Native scheduling was requested only when invitations were enabled for this call; delivery is not verified.');
	}
}
