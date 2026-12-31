<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\L10n\Translator;

/** Fixed Forms copy effects and safe refusals, shared by plans and receipts. */
final class CloneMessages {
	public const GUIDE = 'On Forms 5.5.2, forms_clone_form uses forms.create, native permission to create forms and edit access on the source. It duplicates the active questions, options and their order into a private form owned by the caller. Responses, uploaded files, shares, public links and linked result files are not copied. The native copy adds a localized title suffix and resets access, form state, schedule, anonymity, multiple responses and response editing. The confirmation email configuration is copied, including the recipient question when it is copied. The server setting still determines whether emails can be sent. No email is sent by duplicating a form. forms_clone_question uses forms.edit and native EDIT on the same form, preserves question settings and options, and adds a new native 15-minute edit lock. It does not copy responses, uploads, or confirmation email recipient selection. Both tools require confirm and a current plan; copying from another owner or editing a shared form with forms_clone_question also requires confirm_shared. Confirming a form copy again can create another form. Duplicating a question changes the source form and expires the confirmed plan.';

	/** @return string Uniform missing/edit access refusal. */
	public static function refused(): string {
		return Translator::t('The form or question is unavailable for duplication.');
	}

	/** @return string Unsupported clone version or API. */
	public static function unavailable(): string {
		return Translator::t('Duplicating forms and questions requires the supported Forms 5.5.2 API.');
	}

	/** @return string Archive, lock or structure refusal. */
	public static function questionUnavailable(): string {
		return Translator::t('The question cannot be duplicated in this form. Check its archive status, editing lock and number of questions.');
	}

	/** @return string Source copy validation limit. */
	public static function limit(): string {
		return Translator::t('This form exceeds the verification limit for duplication. Use the Forms interface.');
	}

	/** @return string Follow-up prompt for shared impact. */
	public static function confirmShared(): string {
		return Translator::t('This duplication requires separate confirmation of shared content.');
	}

	/** @return string The native title including its localized suffix does not fit. */
	public static function titleLimit(): string {
		return Translator::t('The title with the copy suffix exceeds 256 characters. Shorten the source title before duplicating.');
	}

	/**
	 * @param int|null $id Created native ID, when known.
	 * @param bool $question Whether the ID identifies a question.
	 * @return string Safe uncertainty after a native attempt.
	 */
	public static function uncertain(?int $id, bool $question): string {
		if ($id !== null) {
			return $question
				? Translator::t('Forms could not verify question copy #%s. Check that question in Forms before trying again.', [$id])
				: Translator::t('Forms could not verify form copy #%s. Check that form in Forms before trying again.', [$id]);
		}
		return Translator::t('Forms could not verify the copy. Check Forms before trying again, because the copy may already exist.');
	}

	/** @return list<string> Native form effects, without source user content. */
	public static function formEffects(): array {
		return [
			Translator::t('The copy belongs to your account and starts private with a new title and active state.'),
			Translator::t('Responses, uploaded files, shares, public links, deleted questions, existing comments and linked result files are not copied.'),
			Translator::t('Opening and expiration dates, expiration display, anonymity, multiple responses and response editing reset to the defaults.'),
			Translator::t('The response limit, completion message and setting that allows comments are copied.'),
			Translator::t('Confirmation email settings are copied. The recipient question is mapped to its copy when present. Duplicating does not send email.'),
		];
	}

	/** @return list<string> Native question effects. */
	public static function questionEffects(): array {
		return [
			Translator::t('The new question keeps the source settings and options. Responses and uploaded files are not copied. The confirmation email recipient selection stays on the original question.'),
			Translator::t('Duplicating a question starts or renews a 15-minute native editing lock.'),
		];
	}
}
