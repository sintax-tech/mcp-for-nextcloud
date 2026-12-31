<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Tables\Integration\ShareAccessApi;

/** Published sharing inspection and partial permission patch. */
final class NodeShareSchema {
	/** @param bool $update Whether this describes the permission write. @return ToolDefinition Published tool under tables.share. */
	public static function definition(bool $update): ToolDefinition {
		$id = ['type' => 'integer', 'minimum' => 1];
		$properties = ['node_type' => ['type' => 'string', 'enum' => ['table', 'view']], 'node_id' => $id];
		$required = array_keys($properties);
		if ($update) {
			$properties += ['share_id' => $id, 'patch' => ['type' => 'object', 'additionalProperties' => false,
				'properties' => array_fill_keys(NodeShareText::PERMISSIONS, ['type' => 'boolean'])],
				'confirm_shared' => ['type' => 'boolean'], PlanState::ARGUMENT => PlanState::property()];
			$required = [...$required, 'share_id', 'patch'];
		}
		return TablesSchema::definition($update ? 'tables_update_share' : 'tables_list_shares', $update
			? 'Change only the supplied permissions on one existing user or group share. Keeps its ID. Plan and confirm with plan_state. An increase also needs confirm_shared.'
			: 'List visible direct shares and applications for one Tables table or view. A public link is reported only as a boolean. Requires tables.share.',
			$properties, $update ? 'share' : 'read', $required, $update, [$update ? ShareAccessApi::UPDATE : ShareAccessApi::LIST],
			grantAnyOf: $update ? null : ['share']);
	}
}
