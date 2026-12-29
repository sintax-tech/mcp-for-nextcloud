<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Importing;

use Closure;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Serializes the confirmed imports of one contact UID with the server's own locking provider, so that two of them cannot both find
 * the UID free and store it in two address books.
 *
 * Only MCP imports take it: a CardDAV client or the Contacts app can still store the UID meanwhile. A held lock is refused, never waited for.
 */
final class ImportLock {
	/** Start of the key; the server keeps 64 characters of a key, this one included. */
	private const PREFIX = 'mcp-contact-import/';

	/** @param ILockingProvider $locks application mutex of the server */
	public function __construct(private ILockingProvider $locks) {
	}

	/**
	 * @param string $uid contact UID
	 * @return string its key, the same for every account: address books are shared
	 */
	public static function key(string $uid): string {
		return self::PREFIX . substr(hash('sha256', $uid), 0, 64 - strlen(self::PREFIX));
	}

	/**
	 * @template T
	 * @param string $uid UID of the card to import
	 * @param Closure(): T $work the last check and the write
	 * @return T what the work returned
	 * @throws ToolFailure when another import holds the UID, or the server's locking excludes nothing; the work did not run
	 */
	public function run(string $uid, Closure $work): mixed {
		$key = self::key($uid);
		try {
			$this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			throw new ToolFailure(Translator::t('Another import of this contact is in progress; nothing was changed. Try again.'));
		}
		try {
			// With file locking disabled the server's provider accepts every lock and holds none.
			if (!$this->locks->isLocked($key, ILockingProvider::LOCK_EXCLUSIVE)) {
				throw new ToolFailure(Translator::t('Importing a contact needs the file locking of the server, which is disabled here; nothing was changed. An administrator can enable it.'));
			}
			return $work();
		} finally {
			$this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}
}
