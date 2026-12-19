<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 Damian Nowak <spam@nowaker.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Migration;

use Closure;
use OCA\Mcp\OAuth\Storage\AssertionReplay;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * private_key_jwt: a nullable `client_auth` on grants (null for every existing grant, which stays a public client's)
 * and the table of spent client assertion identifiers. Adds only; no row is rewritten.
 */
final class Version001800Date20261219000000 extends SimpleMigrationStep {
	/**
	 * @param IOutput $output Native migration output.
	 * @param Closure():ISchemaWrapper $schemaClosure Current application schema.
	 * @param array<string,mixed> $options Native migration options.
	 * @return ISchemaWrapper|null Changed schema, or null when the column and the table already exist.
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$changed = false;
		if ($schema->hasTable('mcp_oauth_tokens') && !$schema->getTable('mcp_oauth_tokens')->hasColumn('client_auth')) {
			$schema->getTable('mcp_oauth_tokens')->addColumn('client_auth', Types::STRING, ['notnull' => false, 'length' => 32]);
			$changed = true;
		}
		if (!$schema->hasTable(AssertionReplay::TABLE)) {
			$table = $schema->createTable(AssertionReplay::TABLE);
			$table->addColumn('jti_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('expires_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$table->setPrimaryKey(['jti_hash']);
			$table->addIndex(['expires_at'], 'mcp_oauth_assert_exp');
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
