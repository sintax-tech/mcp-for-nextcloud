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

	/** @param string $status Aggregate observed result. @param array<string, mixed> $new First-stage evidence. @param array<string, mixed> $old Second-stage evidence. @return string Consequence and explicit non-retry advice without native error details. */
	public static function outcome(string $status, array $new = [], array $old = []): string {
		return match ($status) {
			'applied' => Translator::t('The new series and the shortened original series were verified by reading both objects back. Email delivery is not verified.'),
			'rejected' => Translator::t('The new series was not accepted. The MCP did not attempt to change the original series.'),
			'partial' => self::partial($new, $old),
			default => Translator::t('The result of a split write is uncertain. A series may already have been created or changed, and invitations may have been scheduled. Review the calendar before another action; do not repeat this write automatically.'),
		};
	}

	/** @param array<string, mixed> $new Creation evidence. @param array<string, mixed> $old Truncation evidence. @return string The MCP reports its own actions without assuming that another client left the original untouched. */
	private static function partial(array $new, array $old): string {
		if (in_array($old['write'] ?? '', ['notAttempted', 'rejected'], true)) {
			return ($new['readback'] ?? '') === 'verified'
				? Translator::t('The new series was created and verified. The MCP did not shorten the original series; occurrences from the split may now appear in both series. Review both series before another action; do not repeat this write automatically.')
				: Translator::t('The new series was accepted, but its contents could not be verified. The MCP did not shorten the original series; occurrences may be duplicated from the split. Review both series before another action; do not repeat this write automatically.');
		}
		if (($old['write'] ?? '') === 'accepted') {
			return Translator::t('The shortened original series was accepted, but its readback could not be verified. The new series was created and verified. Review both series before another action; do not repeat this write automatically.');
		}
		return Translator::t('The split is incomplete: the new series was accepted, but both series could not be verified. Review the calendar before choosing another action; do not repeat this write automatically.');
	}

	/** @param string $uid Visible identity from the confirmed preparation. @return string The reference to inspect, only after current disclosure admission. */
	public static function newSeries(string $uid): string { return Translator::t('New series UID: %s.', [$uid]); }

	/** @return string The two confirmed forecasts are potential messages, not evidence of delivery. */
	public static function forecast(): string {
		return Translator::t('These are the potential invitation messages from the confirmed preparation. Native scheduling was requested only when invitations were enabled for this call; delivery is not verified.');
	}
}
