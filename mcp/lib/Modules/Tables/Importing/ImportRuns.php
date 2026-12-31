<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

use OCP\IConfig;

/**
 * Counts the imports a user started into a table. The count is part of the plan, so an approval that was used once is over even
 * when its receipt was lost and the table looks again as it did before.
 */
final class ImportRuns {
	/** Start of the user preference, which outlives a version; the id of the table follows. */
	public const KEY = 'tables_import_runs_';

	/** @param IConfig $config user preferences */
	public function __construct(private IConfig $config) {
	}

	/** @param string $userId authenticated user UID @param int $tableId table @return int imports started so far */
	public function of(string $userId, int $tableId): int {
		return (int)$this->config->getUserValue($userId, 'mcp', self::KEY . $tableId, '0');
	}

	/** @param string $userId authenticated user UID @param int $tableId table @return void counts one more, before Tables is asked */
	public function start(string $userId, int $tableId): void {
		$this->config->setUserValue($userId, 'mcp', self::KEY . $tableId, (string)($this->of($userId, $tableId) + 1));
	}

	/** @param string $userId authenticated user UID @param int $tableId table @return void takes the last count back, when Tables was not asked after all */
	public function cancel(string $userId, int $tableId): void {
		$this->config->setUserValue($userId, 'mcp', self::KEY . $tableId, (string)max(0, $this->of($userId, $tableId) - 1));
	}
}
