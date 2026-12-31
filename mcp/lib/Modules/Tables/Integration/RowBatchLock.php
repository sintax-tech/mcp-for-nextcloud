<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use Closure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\RowBatchMessages;
use OCP\Lock\{ILockingProvider, LockedException};

/**
 * Lets one list of rows at a time check and write a table, with the server's own locking provider. Together with the
 * total of rows the plan binds, it keeps the same approval, sent twice at once, from adding its rows twice.
 *
 * What it does not cover, since Tables itself accepts equal rows:
 * - only the lists of this tool take the lock; the Tables app, its import and tables_create_row do not;
 * - the total can match again when somebody deletes as many rows as were added between two uses of one approval.
 *
 * Returning from acquireLock() is no proof of exclusion: with file locking switched off the server's provider locks
 * nothing and never reports a lock as held. The lock must therefore read as held, or the list is refused before any work.
 */
final class RowBatchLock {
	/** Prefix of the lock key; the table id follows, so tables never wait on each other. */
	public const KEY_PREFIX = 'mcp/tables/rows/';

	/** @param ILockingProvider $locks application mutex provider */
	public function __construct(private ILockingProvider $locks) {
	}

	/**
	 * @template T
	 * @param int $tableId table the rows go to
	 * @param Closure(): T $work the check and the writes
	 * @return T what the work returned
	 * @throws ToolFailure when another list holds the table, or the locking of the server excludes nobody; nothing was run
	 */
	public function run(int $tableId, Closure $work): mixed {
		$key = self::KEY_PREFIX . $tableId;
		try {
			$this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			throw new ToolFailure(RowBatchMessages::busy());
		}
		try {
			if (!$this->locks->isLocked($key, ILockingProvider::LOCK_EXCLUSIVE)) {
				throw new ToolFailure(RowBatchMessages::lockingUnavailable());
			}
			return $work();
		} finally {
			$this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}
}
