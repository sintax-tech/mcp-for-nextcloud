<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Forms\Cloning\CloneFlow;
use OCA\Mcp\Modules\Forms\Integration\StructureCapabilities;

/** Clone schemas reuse Forms grants and the confirmation contract. */
final class CloneTools {
	/** @return list<array> Clone tool definitions in publication order. */
	public static function definitions(): array {
		$common = ['form_id' => FormsSchema::id(), PlanState::ARGUMENT => PlanState::property()];
		return [
			['name' => CloneFlow::FORM, 'operation' => 'create', 'requires' => [StructureCapabilities::CLONE_FORM],
				'description' => 'Duplicate an editable native form into a private form owned by you. Copies active questions, options and confirmation email configuration. No responses, uploads, result file or shares are copied. Reset access and participation settings are shown in the plan. Other owners require confirm_shared.',
				'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['form_id'],
					'properties' => $common + ['confirm_shared' => ['type' => 'boolean', 'default' => false,
						'description' => 'Explicitly confirm duplication from a form owned by someone else.']]]],
			['name' => CloneFlow::QUESTION, 'operation' => 'edit', 'requires' => [StructureCapabilities::CLONE_QUESTION],
				'description' => 'Duplicate an active question and its options in the same editable form. Position is one-based and defaults to the end. The copy keeps question settings. No responses or uploads are copied. A shared form requires confirm_shared and the native edit lock is renewed.',
				'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['form_id', 'question_id'],
					'properties' => $common + FormsSchema::confirmation() + ['question_id' => FormsSchema::id(),
						'position' => FormsSchema::id() + ['maximum' => 2147483647]]]],
		];
	}
}
