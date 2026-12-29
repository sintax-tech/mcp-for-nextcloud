<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\Modules\Forms\Integration\StructureCapabilities;
use OCA\Mcp\Modules\Forms\Sharing\ShareFlow;

/** Closed client-facing schemas for owner-only Forms sharing. */
final class ShareTools {
	/** @return list<array<string,mixed>> Forms sharing definitions in catalog order. */
	public static function definitions(): array {
		$permissions = ['type' => 'array', 'minItems' => 1, 'maxItems' => 3, 'uniqueItems' => true,
			'items' => ['type' => 'string', 'enum' => ShareFlow::PERMISSIONS],
			'description' => 'Native permissions. Submit is required. Results also exposes uploaded files.'];
		return [
			self::row(ShareFlow::LIST, 'List a form’s user, group and Team shares and instance access. Shows whether a public link exists without exposing it.', []),
			self::row(ShareFlow::ADD, 'Add a user, group or Team by exact ID. Use users_search if an account ID is uncertain.', [
				'recipient_type' => ['type' => 'string', 'enum' => array_keys(SharePlan::TYPES)],
				'recipient_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255], 'permissions' => $permissions]),
			self::row(ShareFlow::UPDATE, 'Set submit, edit and results permissions on an existing local share without replacing its ID. Existing results_delete and embed flags stay in place.', [
				'share_id' => FormsSchema::id(), 'permissions' => $permissions]),
			self::row(ShareFlow::REMOVE, 'Remove one local share. Another share or instance access may continue granting access.', ['share_id' => FormsSchema::id()]),
			self::row(ShareFlow::INSTANCE, 'Control whether all signed-in users can respond and whether the form appears in their Forms navigation.', [
				'permit_all_users' => ['type' => 'boolean'], 'show_to_all_users' => ['type' => 'boolean']]),
		];
	}

	/** @return array<string,mixed> Shared Forms metadata and the operation-specific required fields. */
	private static function row(string $tool, string $description, array $fields): array {
		$read = $tool === ShareFlow::LIST;
		$required = ['form_id' => FormsSchema::id()] + $fields;
		return [
			'name' => $tool, 'operation' => $read ? 'read' : 'share', 'grantAnyOf' => ['share'], 'requires' => [StructureCapabilities::SHARE],
			'destructiveHint' => $tool === ShareFlow::REMOVE,
			'description' => $description . ' Requires native ownership and forms.share.'
				. ($read ? '' : ' Review the plan and pass confirm, confirm_shared and plan_state to apply.'),
			'inputSchema' => ['type' => 'object', 'properties' => $required + ($read ? [] : FormsSchema::confirmation()),
				'required' => array_keys($required), 'additionalProperties' => false],
		];
	}
}
