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
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Serializes the confirmed imports of one contact UID with the server's own locking provider, so that two of them cannot both find
 * the UID free and store it in two address books.
 *
 * Only MCP imports take it: a CardDAV client or the Contacts app can still store the UID meanwhile. A held lock is refused, never waited for.
 *
 * A lock the server could not release stays with its provider, which has no owner to ask: a Redis key until its TTL ends, a row of
 * `file_locks` until the expired locks are cleaned. Until then, imports of that UID are refused as in progress.
 */
final class ImportLock {
	/** Start of the key; the server keeps 64 characters of a key, this one included. */
	private const PREFIX = 'mcp-contact-import/';

	/**
	 * @param ILockingProvider $locks application mutex of the server
	 * @param LoggerInterface $logger where a lock that was not released is reported
	 */
	public function __construct(private ILockingProvider $locks, private LoggerInterface $logger) {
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
	 * @return T what the work returned, even when the lock could not be released afterwards
	 * @throws ToolFailure when another import holds the UID, or the server's locking fails or excludes nothing; the work did not run
	 */
	public function run(string $uid, Closure $work): mixed {
		$key = self::key($uid);
		$this->acquire($key);
		try {
			return $work();
		} finally {
			$this->release($key);
		}
	}

	/**
	 * @param string $key key of the UID
	 * @return void
	 * @throws ToolFailure when the lock is not held afterwards
	 */
	private function acquire(string $key): void {
		$free = false;
		try {
			// The server releases a key whoever holds it, so a failure below may only release one that was free just before.
			$free = !$this->locks->isLocked($key, ILockingProvider::LOCK_EXCLUSIVE);
			if (!$free) {
				throw new LockedException($key);
			}
			$this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
			$held = $this->locks->isLocked($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			throw new ToolFailure(Translator::t('Another import of this contact is in progress; nothing was changed. Try again.'));
		} catch (Throwable $failure) {
			if ($free) {
				$this->release($key);
			}
			throw new ToolFailure(Translator::t('The server could not lock this contact for the import; nothing was changed. Try again.'), 0, $failure);
		}
		if (!$held) {
			// With file locking disabled the server's provider accepts every lock and holds none.
			$this->release($key);
			throw new ToolFailure(Translator::t('Importing a contact needs the file locking of the server, which is disabled here; nothing was changed. An administrator can enable it.'));
		}
	}

	/**
	 * Releases the lock without hiding what the import did: a failure is only logged, with the key, which holds a hash of the UID.
	 *
	 * @param string $key key of the UID
	 * @return void
	 */
	private function release(string $key): void {
		try {
			$this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (Throwable $failure) {
			$this->logger->warning('The lock of a contact import could not be released', ['app' => 'mcp', 'key' => $key, 'exception' => $failure]);
		}
	}
}
