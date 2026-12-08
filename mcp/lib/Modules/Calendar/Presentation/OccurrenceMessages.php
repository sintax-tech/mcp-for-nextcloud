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
	/** Fixed English description of the RSVP-only input. */
	public const PARTICIPATION = 'Change only your own participation status on the occurrence selected by recurrenceId. You must already be an attendee. Do not combine with any other event change. Needs calendar.edit, calendar.recurrence and calendar.occurrence.edit; send_invitations controls the native reply to the organizer.';
	/** Fixed English addition to the existing update-tool description. */
	public const UPDATE = ' With recurrenceId, edits only the occurrence identified by its original start. Needs calendar.edit, calendar.recurrence and calendar.occurrence.edit; omit recurrence. Ordinary occurrence edits require organizer authority unless the series has no attendees. participationStatus instead changes only your own existing attendee answer, with no other mutation in the same call.';

	/** Static source texts only. */
	private function __construct() {}

	/** @return string Read identity is omitted when either the instance or its master is not fully visible. */
	public static function identityNote(): string {
		return Translator::t('When an occurrence and its series master are fully visible, recurring items include recurrenceId (the original start, not a moved start), recurrence (the stored rule, dates, exceptDates and ends), exception and cancelled. Single events, busy-only items and hidden series do not expose these fields. Cancelled occurrences remain omitted from the event list.');
	}

	/** @return string Original-instance editing and RSVP are distinct operations with the same cumulative grants. */
	public static function editNote(): string {
		return Translator::t('calendar_update_event with recurrenceId changes only that original occurrence and needs calendar.edit, calendar.recurrence and calendar.occurrence.edit. Other series components remain unchanged. Occurrence fields may be changed only by the organizer or when the series has no attendees. participationStatus changes only the actor\'s own existing attendee answer, must be used with recurrenceId and cannot be combined with other changes. send_invitations controls native REQUEST or REPLY scheduling; email delivery is not verified.');
	}

	/** @return string Missing identity is distinct from a malformed date supplied by the caller. */
	public static function missingSelector(): string {
		return Translator::t('participationStatus and occurrence edits need recurrenceId, the original start of the occurrence.');
	}

	/** @return string Refusal before changing either a component or its series. */
	public static function seriesArguments(): string {
		return Translator::t('The recurrence argument changes the whole series and cannot be combined with recurrenceId.');
	}

	/** @return string RSVP cannot carry unrelated mutations or target another participant. */
	public static function participationOnly(): string {
		return Translator::t('participationStatus changes only your own answer and cannot be combined with another event change.');
	}

	/** @return string Unsupported own-PARTSTAT value. */
	public static function invalidParticipation(): string {
		return Translator::t('participationStatus must be NEEDS-ACTION, ACCEPTED, TENTATIVE or DECLINED.');
	}

	/** @return string Actor is not unambiguously invited to this selected component. */
	public static function notAttendee(): string {
		return Translator::t('Only an attendee already present on the selected occurrence can change their own participationStatus.');
	}

	/** @return string Native REPLY consequence shown before approval. */
	public static function previewReply(): string {
		return Translator::t('After approval, Nextcloud may schedule a reply with your participation status to the organizer. Sending and delivery are not guaranteed.');
	}

	/** @return string Native pipeline handoff does not prove a reply was received. */
	public static function replyHandedOver(): string {
		return Translator::t('The participation change was handed to CalDAV scheduling; delivery of a reply is not verified.');
	}

	/** @return string Explicit suppression of native participation scheduling. */
	public static function replySuppressed(): string {
		return Translator::t('No participation reply was scheduled in this change.');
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
