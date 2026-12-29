<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\TablesSessionGuard;

/** The native counts of the Tables screen, only on versions whose counts were read and compared. */
final class RowCounter {
	/**
	 * @param TablesServices $services native counts
	 * @param TablesSessionGuard $session checks the session is the caller's, whose rights the count of a table uses
	 * @param TablesWriteCapabilities $capabilities installed version and its members
	 */
	public function __construct(private TablesServices $services, private TablesSessionGuard $session, private TablesWriteCapabilities $capabilities) {
	}

	/**
	 * @param string $type 'table' or 'view'
	 * @param int $id node
	 * @param string $userId authenticated user UID
	 * @return int|null what Tables counts, 0 also when its count failed; null on a version without evidence
	 * @throws ToolFailure when the user may not count, or Tables failed
	 */
	public function count(string $type, int $id, string $userId): ?int {
		if (!$this->capabilities->countsRows()) {
			return null;
		}
		$this->session->assertCaller($userId);
		$rows = $this->services->rowService($userId);
		$views = $type === 'view' ? $this->services->viewMapper($userId) : null;
		return TablesCalls::run(static fn (): int => $views === null ? $rows->getRowsCount($id) : $rows->getViewRowsCount($views->find($id), $userId));
	}
}
