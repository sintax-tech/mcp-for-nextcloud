<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\L10n\Translator;

/** Localized refusals and user-facing consequences of changing a form. */
final class SettingsMessages {
	public const GUIDE = 'Forms settings use the separate forms.settings grant and native EDIT. Configure only the provided fields. Use RFC 3339 timestamps with a timezone and null to clear an opening date or deadline. Opening dates require Forms 5.5 or later among supported releases. State changes are separate writes; only the owner can archive or take a form out of the archive. Reactivation leaves the form closed until it is opened separately. Retitling can move the native upload folder. Confirmation email settings apply to future responses. Preview and confirm each change using plan_state; shared forms require confirm_shared.';

	/** @return string Uniform settings refusal. */
	public static function refused(): string { return Translator::t('Form settings are unavailable or no longer permitted.'); }

	/** @return string Version-specific opening date refusal. */
	public static function opens(): string { return Translator::t('Setting an opening date requires Forms 5.5.0 or later among the supported releases.'); }

	/** @return string Refusal for conflicting dates. */
	public static function dates(): string { return Translator::t('The opening date must be earlier than the deadline.'); }

	/** @return string Refusal for an unauthorized state transition. */
	public static function owner(): string { return Translator::t('Only the form owner can archive this form or take it out of the archive.'); }

	/** @return string Refusal for an incompatible archived state. */
	public static function archived(): string { return Translator::t('Reactivate the archived form before making other changes.'); }

	/** @return string Email policy or recipient refusal. */
	public static function email(): string { return Translator::t('Confirmation email requires an active email question in this form and permission from the Forms administrator.'); }

	/** @return string Generic refusal when retitling could move or merge unsafe folders. */
	public static function uploads(): string { return Translator::t('The Forms upload folder could not be verified for this title change.'); }

	/** @return string Existing upload effect and concurrency limit. */
	public static function rename(): string { return Translator::t('Changing the title can rename the form’s upload folder. Concurrent changes in Forms or Files can affect that move.'); }

	/** @return string Future native email effect. */
	public static function futureEmail(bool $enabled): string {
		return $enabled
			? Translator::t('Forms can send confirmation emails after future submissions. Saving these settings sends no email.')
			: Translator::t('While confirmation email is off, new submissions do not trigger it. Saving these settings sends no email.');
	}

	/** @return string Explains the native subject and body defaults. */
	public static function emailDefaults(): string { return Translator::t('Forms uses its standard message for an empty confirmation subject or body.'); }

	/** @return string Response count privacy limit. */
	public static function noCount(): string { return Translator::t('The current response count could not be checked with your results access.'); }

	/** @return string Result count consequence. */
	public static function limitReached(): string { return Translator::t('The requested response limit is at or below the current number of responses. New responses will be blocked by Forms.'); }

	/** @return string Deadline and closed-state effect. */
	public static function newResponses(): string { return Translator::t('Closing the form or moving the deadline earlier can block new responses. Reopening remains subject to the opening date, deadline and response limit.'); }

	/** @return string Display for an unset native date. */
	public static function noDate(): string { return Translator::t('No date'); }

	/** @return string Effect of taking a form out of the archive. */
	public static function reactivation(): string { return Translator::t('The form will leave the archive and stay closed. Open it separately to accept responses.'); }

	/** @return string Effect of setting a future opening date. */
	public static function scheduledOpening(): string { return Translator::t('The new opening date can block submissions until that date.'); }

	/** @return string Public-link exception to one response per person. */
	public static function publicLink(): string { return Translator::t('A public link lets people submit multiple times even when multiple submissions are turned off.'); }

	/** @return string Delivery and ownership of the recipient address. */
	public static function unverifiedRecipient(): string { return Translator::t('Forms sends the email to the address entered in the recipient question without verifying who owns it.'); }

	/** @return string Warning for an indeterminate native update. */
	public static function uncertain(): string { return Translator::t('The native update could not be fully verified. Inspect the form before trying again.'); }
}
