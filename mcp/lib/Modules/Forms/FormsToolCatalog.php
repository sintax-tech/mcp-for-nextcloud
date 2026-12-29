<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms;

/** The seven published Forms tools, in their original tools/list order. */
final class FormsToolCatalog {
	/** @var list<class-string<\OCA\Mcp\Mcp\Tools\Tool>> ordered tool classes */
	public const TOOLS = [
		Tools\ListForms::class,
		Tools\ReadForm::class,
		Tools\ListSubmissions::class,
		Tools\ReadSubmission::class,
		Tools\CreateForm::class,
		Tools\UpdateQuestion::class,
		Tools\UpdateOption::class,
		Tools\AddQuestion::class,
		Tools\ReorderQuestions::class,
		Tools\AddOptions::class,
		Tools\ReorderOptions::class,
		Tools\DeleteQuestion::class,
		Tools\DeleteOption::class,
		Tools\ChangeQuestionType::class,
		Tools\ConfigureForm::class,
		Tools\SetFormState::class,
		Tools\SetConfirmationEmail::class,
		Tools\ListFormShares::class,
		Tools\ShareForm::class,
		Tools\UpdateFormShare::class,
		Tools\UnshareForm::class,
		Tools\SetFormInstanceAccess::class,
		Tools\CreateFormLink::class,
		Tools\RevokeFormLink::class,
		Tools\SummarizeSubmissions::class,
		Tools\ExportSubmissions::class,
		Tools\CloneForm::class,
		Tools\CloneQuestion::class,
		Tools\DeleteForm::class,
	];

	/** @var array<string,list<array{kind:string,id:string,calendar?:string}>|false> Optional Activity target, or explicit omission. */
	public const ACTIVITY_TARGETS = [
		'forms_create_form' => [['kind' => 'form', 'id' => 'applied.formId']],
		'forms_update_question' => [['kind' => 'form', 'id' => 'target.formId']],
		'forms_update_option' => [['kind' => 'form', 'id' => 'target.formId']],
		'forms_add_question' => [['kind' => 'form', 'id' => 'target.formId']],
		'forms_reorder_questions' => [['kind' => 'form', 'id' => 'target.formId']],
		'forms_add_option' => [['kind' => 'form', 'id' => 'target.formId']],
		'forms_reorder_options' => [['kind' => 'form', 'id' => 'target.formId']],
		'forms_delete_question' => false,
		'forms_delete_option' => false,
		'forms_change_question_type' => [['kind' => 'form', 'id' => 'target.formId']],
		'forms_configure' => [['kind' => 'form', 'id' => 'formId']],
		'forms_set_state' => [['kind' => 'form', 'id' => 'formId']],
		'forms_set_confirmation_email' => [['kind' => 'form', 'id' => 'formId']],
		'forms_share' => false,
		'forms_update_share' => false,
		'forms_unshare' => false,
		'forms_set_instance_access' => false,
		'forms_create_link' => false,
		'forms_revoke_link' => false,
		'forms_export_submissions' => false,
		'forms_clone_form' => [['kind' => 'form', 'id' => 'formId']],
		'forms_clone_question' => [['kind' => 'form', 'id' => 'formId']],
		'forms_delete_form' => false,
	];

	/** Prevents construction of the ordered catalog. */
	private function __construct() {
	}
}
