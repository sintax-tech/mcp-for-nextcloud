<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Reading;

use OCA\Mcp\Platform\FileAccess\ExclusiveLocking;
use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/** User-local state for explicit MCP syncs. It never claims the timestamp of a native background message sync. */
final class MailSyncState {
	public const KEY = 'mail_sync_state';
	public const INTERVAL = 60;

	/** @param IConfig $config Official user preference store. @param IUserConfig $users Native cache invalidation. @param ILockingProvider $locks Cross-request user lock. */
	public function __construct(private IConfig $config, private IUserConfig $users, private ILockingProvider $locks) {}

	/** @param string $userId Actor. @param bool $repair Rewrite invalid state only while holding the user lock. @return array<string,array{attempt:int,success?:int,generation?:string}> Persisted attempts and successes. */
	public function read(string $userId, bool $repair = false): array {
		$raw = $this->config->getUserValue($userId, 'mcp', self::KEY, '{}');
		$data = json_decode($raw, true);
		$entries = array_filter(is_array($data) ? $data : [], static fn (mixed $entry, int|string $key): bool =>
			is_string($key) && preg_match('/^[1-9][0-9]*:(?:folders|[1-9][0-9]*)$/D', $key) === 1
			&& is_array($entry) && is_int($entry['attempt'] ?? null) && $entry['attempt'] >= 0
			&& (!isset($entry['success']) || (is_int($entry['success']) && $entry['success'] > 0))
			&& (!isset($entry['generation']) || (is_string($entry['generation']) && ctype_digit($entry['generation']))), ARRAY_FILTER_USE_BOTH);
		if ($repair && (!is_array($data) || $entries !== $data)) { $this->write($userId, $entries); }
		return $entries;
	}

	/** @param string $userId Actor. @param array<string,mixed> $entries Per-target state. @return void */
	public function write(string $userId, array $entries): void {
		$this->config->setUserValue($userId, 'mcp', self::KEY, json_encode((object)$entries, JSON_THROW_ON_ERROR));
	}

	/** @param array<string,mixed> $entries State. @param array<int,list<int>> $inventory Native owned accounts and folders. @return array<string,mixed> State without removed accounts or folders. */
	public static function prune(array $entries, array $inventory): array {
		return array_filter($entries, static function (string $key) use ($inventory): bool {
			[$account, $target] = explode(':', $key, 2) + [1 => ''];
			return isset($inventory[(int)$account]) && ($target === 'folders' || in_array((int)$target, $inventory[(int)$account], true));
		}, ARRAY_FILTER_USE_KEY);
	}

	/** @param string $userId Actor. @param \Closure():array $work Work under the user lock. @return array<string,mixed> Receipt. */
	public function exclusive(string $userId, \Closure $work): array {
		if (!ExclusiveLocking::available($this->config, $this->locks)) {
			return ['outcome' => 'unavailable', 'retryable' => false];
		}
		$key = 'mcp-mail-sync/' . substr(hash('sha256', $userId), 0, 50);
		try {
			$this->locks->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException) {
			return ['outcome' => 'conflict', 'retryable' => true, 'reason' => 'user_sync_in_progress', 'retryAfterSeconds' => self::INTERVAL];
		}
		try {
			$this->users->clearCache($userId, false);
			return $work();
		} finally {
			$this->locks->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}
}
