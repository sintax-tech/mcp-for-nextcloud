<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

use OCA\Mcp\L10n\Translator;

/** Translated display titles for Forms tools. */
final class FormsToolTitles {
	private function __construct() {
	}

	/**
	 * @param string $name Technical tool name.
	 * @return string|null Localized Forms tool title, when known.
	 */
	public static function known(string $name): ?string {
		return match ($name) {
			'forms_list_forms' => Translator::t('List forms'),
			'forms_read_form' => Translator::t('Read form'),
			'forms_list_submissions' => Translator::t('List form submissions'),
			'forms_read_submission' => Translator::t('Read form submission'),
			'forms_summarize_submissions' => Translator::t('Summarize form responses'),
			'forms_export_submissions' => Translator::t('Export form responses'),
			'forms_delete_form' => Translator::t('Permanently delete an empty form'),
			'forms_clone_form' => Translator::t('Duplicate a form'),
			'forms_clone_question' => Translator::t('Duplicate a form question'),
			'forms_create_form' => Translator::t('Create a form'),
			'forms_configure' => Translator::t('Configure form'),
			'forms_set_state' => Translator::t('Set form state'),
			'forms_create_link' => Translator::t('Create public form link'),
			'forms_revoke_link' => Translator::t('Revoke public form link'),
			'forms_list_shares' => Translator::t('List form shares'),
			'forms_share' => Translator::t('Share form'),
			'forms_update_share' => Translator::t('Update form share'),
			'forms_unshare' => Translator::t('Remove form share'),
			'forms_set_instance_access' => Translator::t('Set form instance access'),
			'forms_set_confirmation_email' => Translator::t('Set form confirmation email'),
			'forms_update_question' => Translator::t('Edit a form question'),
			'forms_update_option' => Translator::t('Edit a form option'),
			'forms_add_question' => Translator::t('Add a form question'),
			'forms_reorder_questions' => Translator::t('Reorder form questions'),
			'forms_add_option' => Translator::t('Add form options'),
			'forms_reorder_options' => Translator::t('Reorder form options'),
			'forms_delete_question' => Translator::t('Delete a form question'),
			'forms_delete_option' => Translator::t('Delete a form option'),
			'forms_change_question_type' => Translator::t('Change a form question type'),
			default => null,
		};
	}
}
