<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\L10n\Translator;

/** Cancellation texts; translations and ToolTitles are composed only in the reserved-file window. */
final class CancelOccurrenceMessages {
	/** Fixed English tool description; the existing whole-object delete API is unchanged. */
	public const TOOL = 'Cancels one recurring occurrence selected by its original start, not its moved start, and never deletes the whole object. Needs calendar.delete, calendar.recurrence and calendar.occurrence.delete. Only the organizer or a series without attendees can be changed. The first occurrence may be cancelled; the last remaining occurrence of a finite series is refused, so use calendar_delete_event for the whole series. Nextcloud schedules native CANCEL for a new cancelled override, or an update REQUEST for an existing override; no email delivery is verified.';
	/** Typed original identity with cancellation-specific cumulative authority. */
	public const SELECTOR = 'Original start of the occurrence to cancel: YYYY-MM-DD for an all-day series or an ISO instant with Z/offset for a timed series. Needs calendar.delete, calendar.recurrence and calendar.occurrence.delete. Other occurrences and the UID stay unchanged.';
	/** Static text source only. */
	private function __construct() {}

	/** @return string The required original selector was omitted, rather than malformed. */
	public static function missingSelector(): string {
		return Translator::t('Cancelling an occurrence needs recurrenceId, the original start of the occurrence.');
	}

	/** @return string Last-instance refusal before a proposal mutates anything. */
	public static function lastOccurrence(): string {
		return Translator::t('This is the last remaining occurrence of the finite series. Use calendar_delete_event to delete the whole series instead.');
	}

	/** @return string Cancellation changes the object without putting it into the calendar trash. */
	public static function consequence(): string {
		return Translator::t('This cancels one occurrence inside the stored series. The series remains stored and this change does not use the calendar trash.');
	}

	/** @param string $mode Proposed native representation. @param bool $existing Original identity already had an override. @return string Scheduling consequence for the plan; never an e-mail delivery promise. */
	public static function scheduling(string $mode, bool $existing): string {
		if ($mode === 'already-cancelled') { return Translator::t('This occurrence is already cancelled. No write or invitation will be scheduled.'); }
		if ($mode === 'cancelled-override') {
			return $existing ? Translator::t('Nextcloud may schedule an update REQUEST for this already changed occurrence, rather than a CANCEL. Sending and delivery are not guaranteed.')
				: Translator::t('Nextcloud may schedule a CANCEL for this original occurrence and updates to the series. Sending and delivery are not guaranteed.');
		}
		return Translator::t('The original occurrence will be excluded from the series. Nextcloud may schedule native series updates; sending and delivery are not guaranteed.');
	}

	/** @param string $status Applied, partial or uncertain readback. @return string Honest cancellation result and explicit non-retry advice. */
	public static function receipt(string $status): string {
		return match ($status) {
			'applied' => Translator::t('The occurrence cancellation was verified by reading the series back.'),
			'partial' => Translator::t('The series was written, but its readback does not fully confirm the occurrence cancellation. Do not repeat the write automatically.'),
			default => Translator::t('The result of the occurrence cancellation could not be verified. Read the series before deciding what to do; do not repeat the write automatically.'),
		};
	}
}
