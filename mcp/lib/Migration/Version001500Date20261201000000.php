<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Migration;

use Closure;
use OCA\Mcp\Db\GroupResourceScopeMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Adds only group-identity scope tables, with no seeds, legacy changes or foreign-key lifecycle coupling. */
final class Version001500Date20261201000000 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output Native migration output.
	 * @param Closure():ISchemaWrapper $schemaClosure Current application schema.
	 * @param array<string,mixed> $options Native migration options.
	 * @return ISchemaWrapper|null Changed schema, or null when both tables already exist.
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$changed = false;
		foreach ([GroupResourceScopeMapper::MODES_TABLE, GroupResourceScopeMapper::ITEMS_TABLE] as $name) {
			if ($schema->hasTable($name)) { continue; }
			$table = $schema->createTable($name);
			$table->addColumn('group_key', Types::STRING, ['length' => 64, 'notnull' => true]);
			$table->addColumn('module', Types::STRING, ['length' => 32, 'notnull' => true]);
			if ($name === GroupResourceScopeMapper::MODES_TABLE) {
				$table->addColumn('group_id', Types::TEXT, ['notnull' => true]);
				$table->addColumn('policy_rev', Types::BIGINT, ['notnull' => true]);
				$table->setPrimaryKey(['group_key', 'module']);
			} else {
				$table->addColumn('resource_key', Types::STRING, ['length' => 64, 'notnull' => true]);
				$table->addColumn('resource_id', Types::TEXT, ['notnull' => true]);
				$table->setPrimaryKey(['group_key', 'module', 'resource_key']);
			}
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
