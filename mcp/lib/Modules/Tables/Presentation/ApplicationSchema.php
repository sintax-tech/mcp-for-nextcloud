<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Tables\Applications\ApplicationItems;
use OCA\Mcp\Modules\Tables\Integration\ApplicationApi;

/** Catalog descriptions and closed input shapes for the five application tools. */
final class ApplicationSchema {
	public const LIST = 'tables_list_applications';
	public const READ = 'tables_read_application';
	public const CREATE = 'tables_create_application';
	public const UPDATE = 'tables_update_application';
	public const ITEMS = 'tables_set_application_items';
	public const WRITES = [self::CREATE, self::UPDATE, self::ITEMS];

	/** @param string $tool Known application tool. @return ToolDefinition Published tool and its capability requirement. */
	public static function definition(string $tool): ToolDefinition {
		$id = ['application_id' => self::id()];
		$settings = [
			'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
			'icon' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Material Design icon name available in Tables. New applications default to apps.'],
			'description' => ['type' => 'string', 'maxLength' => 2000],
		];
		[$description, $properties, $required] = match ($tool) {
			self::LIST => [ApplicationMessages::LIST, ['offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 2147483647],
				'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]], []],
			self::READ => [ApplicationMessages::READ, $id, ['application_id']],
			self::CREATE => [ApplicationMessages::CREATE, $settings + ['items' => self::items(false)], ['name']],
			self::UPDATE => [ApplicationMessages::UPDATE, $id + $settings, ['application_id']],
			self::ITEMS => [ApplicationMessages::ITEMS, $id + ['changes' => self::items(true)], ['application_id', 'changes']],
		};
		$write = in_array($tool, self::WRITES, true);
		if ($write) {
			$properties += ['confirm_shared' => ['type' => 'boolean', 'description' => 'Confirm the application audience impact after reviewing the plan.'],
				PlanState::ARGUMENT => PlanState::property()];
		}
		return TablesSchema::definition($tool, $description, $properties, $write ? 'apps' : 'read', $required,
			$tool === self::ITEMS, [ApplicationApi::KEY]);
	}

	/** @return array Exact native positive ID. */
	private static function id(): array { return ['type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647]; }

	/** @param bool $changes Whether the request specifies named actions. @return array Bounded list of item objects. */
	private static function items(bool $changes): array {
		$properties = ['type' => ['type' => 'string', 'enum' => ['table', 'view']], 'id' => self::id(),
			'permissions' => ['type' => 'array', 'maxItems' => 5, 'uniqueItems' => true,
				'items' => ['type' => 'string', 'enum' => ['read', 'create', 'update', 'delete', 'manage']],
				'description' => 'Read is always included. Omit this field when removing an item.']];
		if ($changes) $properties['action'] = ['type' => 'string', 'enum' => ['add', 'remove', 'set_permissions']];
		return ['type' => 'array', 'minItems' => $changes ? 1 : 0, 'maxItems' => ApplicationItems::MAX,
			'items' => ['type' => 'object', 'additionalProperties' => false, 'properties' => $properties,
				'required' => $changes ? ['action', 'type', 'id'] : ['type', 'id']]];
	}
}
