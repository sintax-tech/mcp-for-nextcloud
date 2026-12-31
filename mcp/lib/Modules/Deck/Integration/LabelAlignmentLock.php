<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\Lock\{ILockingProvider, LockedException};

/** Serializes MCP alignments per destination while they check and apply a change. */
final class LabelAlignmentLock {
	/** @param ILockingProvider $locks Nextcloud's shared lock provider. */
	public function __construct(private ILockingProvider $locks) {}

	/** @param int $id Destination board. @param callable():void $work Revalidation and effect.
	 * @return void Refuse before writing if another alignment holds the board or locking is disabled. */
	public function run(int $id, callable $work): void {
		$key = 'mcp/deck/label-alignment/' . $id;
		try {
			$this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			throw new ToolFailure(Translator::t('Another label alignment holds this Deck board.'));
		}
		try {
			if (!$this->locks->isLocked($key, ILockingProvider::LOCK_EXCLUSIVE)) {
				throw new ToolFailure(Translator::t('Deck label alignment requires active server locking.'));
			}
			$work();
		} finally {
			$this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}
}
