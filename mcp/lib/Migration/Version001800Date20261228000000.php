<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Migration;

use Closure;
use OCA\Mcp\Db\ClientAssertionMapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Adds assertion replay history and preserves client authentication across refresh rotation. */
final class Version001800Date20261228000000 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output Migration output.
	 * @param Closure():ISchemaWrapper $schemaClosure Current schema.
	 * @param array<string,mixed> $options Migration options.
	 * @return ISchemaWrapper|null Changed schema.
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$changed = false;
		foreach (['mcp_oauth_tokens', 'mcp_oauth_spent'] as $name) {
			$table = $schema->getTable($name);
			if (!$table->hasColumn('client_auth_method')) {
				$table->addColumn('client_auth_method', Types::STRING, ['length' => 16, 'notnull' => false]);
				$changed = true;
			}
		}
		if (!$schema->hasTable(ClientAssertionMapper::TABLE)) {
			$table = $schema->createTable(ClientAssertionMapper::TABLE);
			$table->addColumn('assertion_key', Types::STRING, ['length' => 64, 'notnull' => true]);
			$table->addColumn('expires_at', Types::BIGINT, ['notnull' => true]);
			$table->setPrimaryKey(['assertion_key']);
			$table->addIndex(['expires_at'], 'mcp_oauth_assertions_exp');
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
