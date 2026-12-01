<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Access\ResourceScope\TablesObjectScope;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;
use OCA\Mcp\Modules\Tables\Checking\{TableScope, TableParents};

/** Uses the current native table of a Tables notification object, never its historical params/title/link. */
final class TablesObjectTables implements TablesObjectScope {
	/** Native object names from both pinned ActivityManager/NotificationHelper versions. */
	private const KINDS = ['tables_table' => 'table', 'tables_view' => 'view', 'tables_column' => 'column', 'tables_row' => 'row'];
	/** @param TableScope $scope Current selection. @param TableParents $parents Current native metadata, without cell values. */
	public function __construct(private TableScope $scope, private TableParents $parents) {}
	/** {@inheritDoc} */
	public function allows(string $uid, string $type, string $id): bool {
		if (!$this->scope->restricted($uid)) return true;
		if (!isset(self::KINDS[$type]) || !(new DecimalIdentity())->accepts($id)
			|| strlen($id) > strlen((string)PHP_INT_MAX) || (strlen($id) === strlen((string)PHP_INT_MAX) && strcmp($id, (string)PHP_INT_MAX) > 0)) return false;
		$kind = self::KINDS[$type];
		$table = $kind === 'table' ? (int)$id : $this->parents->tableOf($uid, $kind, (int)$id);
		if ($table === null || !$this->scope->allows($uid, $table)) return false;
		return $this->parents->tableOf($uid, 'table', $table) === $table;
	}
}
