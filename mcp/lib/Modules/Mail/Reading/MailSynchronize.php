<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Reading;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\{MailGateway, MailMessageGateway, MailSyncNative, MailSyncProfile};
use Psr\Log\{LoggerInterface, NullLogger};
use OCA\Mcp\Modules\Mail\Locating\{MailCacheGeneration, MailResourceScope};
use OCA\Mcp\Modules\Mail\Presentation\{MailMessages, MailSyncMessages};

/** Scoped native refresh and its shared, per-target cooldown. */
final class MailSynchronize {
	/** Limits remote work even when a call targets an entire account. */
	private const MAX_FOLDERS = 20;

	/** @param MailGateway $accounts Owned scoped accounts. @param MailMessageGateway $messages Scoped folders. @param MailResourceScope $scope Account vs folder-level admission. @param MailSyncNative $native Optional Mail boundary. @param MailSyncState $state Cooldown and receipts. */
	public function __construct(private MailGateway $accounts, private MailMessageGateway $messages, private MailResourceScope $scope, private MailSyncNative $native, private MailSyncState $state, private LoggerInterface $logger = new NullLogger()) {}

	/** @param string $userId Actor. @param string $kind mailbox, folders, or account. @param int|null $accountId Account ID. @param int|null $mailboxId Folder ID. @return array<string,mixed> Sync receipt. */
	public function run(string $userId, string $kind, ?int $accountId, ?int $mailboxId, bool $refreshTree = true): array {
		$start = hrtime(true);
		if ($kind === 'mailbox' && $mailboxId !== null) {
			$mailbox = $this->messages->mailbox($userId, $mailboxId);
			if ($mailbox === null || ($accountId !== null && (int)$mailbox->getAccountId() !== $accountId)) {
				throw new ToolFailure(MailMessages::mailboxNotFound());
			}
			$accountId = (int)$mailbox->getAccountId();
		} elseif (!in_array($kind, ['account', 'folders'], true) || $mailboxId !== null || $accountId === null) {
			throw new ToolFailure(MailSyncMessages::scope());
		}
		$account = $this->accounts->ownedAccount($userId, $accountId) ?? throw new ToolFailure(MailMessages::accountNotFound());
		$wholeAccount = $this->scope->allowsAccount($userId, $accountId);
		if ($kind === 'folders' && !$wholeAccount) {
			throw new ToolFailure(MailSyncMessages::treeScope());
		}
		$this->native->admit($userId, $account);
		$receipt = $this->state->exclusive($userId, function () use ($userId, $kind, $account, $accountId, $mailboxId, $wholeAccount, $refreshTree): array {
			$folders = $kind === 'account' ? $this->messages->mailboxes($userId, $account) : [];
			if (count($folders) > self::MAX_FOLDERS) {
				throw new ToolFailure(MailSyncMessages::folderLimit());
			}
			$current = $this->state->read($userId, repair: true);
			$entries = MailSyncState::prune($current, $this->native->inventory($userId));
			$outcomes = [];
			$tree = $kind === 'folders' || ($kind === 'account' && $wholeAccount && $refreshTree);
			if ($tree) {
				$outcomes[] = $this->attempt($userId, $accountId . ':folders', null, $entries, fn () => $this->native->folders($userId, $account));
			}
			if ($kind !== 'folders') {
				$folders = $mailboxId !== null ? array_filter([$this->messages->mailbox($userId, $mailboxId)])
					: ($tree ? $this->messages->mailboxes($userId, $account) : $folders);
				if (count($folders) > self::MAX_FOLDERS) {
					$outcomes[] = ['mailboxId' => null, 'outcome' => 'skipped', 'retryable' => false, 'reason' => 'folder_limit'];
					$folders = [];
				}
				$partial = null;
				foreach ($folders as $folder) {
					$id = (int)$folder->getId();
					if ((int)$folder->getAccountId() !== $accountId) {
						throw new ToolFailure(MailMessages::mailboxNotFound());
					}
					if ($partial !== null) {
						$outcomes[] = ['mailboxId' => $id, 'outcome' => 'pending', 'retryable' => true,
							'reason' => 'previous_folder_partial', 'retryAfterSeconds' => $partial];
						continue;
					}
					if ($folder->getSelectable() === false) {
						$outcomes[] = ['mailboxId' => $id, 'outcome' => 'not_selectable', 'retryable' => false];
						continue;
					}
					$result = $this->attempt($userId, $accountId . ':' . $id, $id, $entries,
						fn () => $this->native->mailbox($userId, $account, $folder));
					$outcomes[] = $result;
					if ($result['outcome'] === 'partial') {
						$partial = $result['retryAfterSeconds'];
					}
				}
			}
			$entries = MailSyncState::prune($entries, $this->native->inventory($userId));
			if ($entries !== $current) { $this->state->write($userId, $entries); }
			return ['outcomes' => $outcomes];
		});
		return ['accountId' => $accountId, 'scope' => $kind, 'durationMs' => intdiv(hrtime(true) - $start, 1_000_000)] + $receipt;
	}

	/** @param string $userId Actor. @param string $key Stable target key across scopes. @param int|null $mailboxId Folder ID, null for the tree. @param array<string,mixed> $entries Per-target state. @param \Closure():string $sync Native refresh. @return array<string,mixed> Target outcome. */
	private function attempt(string $userId, string $key, ?int $mailboxId, array &$entries, \Closure $sync): array {
		$now = time();
		$target = ['mailboxId' => $mailboxId];
		$remaining = ($entries[$key]['attempt'] ?? 0) + MailSyncState::INTERVAL - $now;
		if ($remaining > 0) { return $target + ['outcome' => 'cooldown', 'retryable' => true, 'retryAfterSeconds' => min($remaining, MailSyncState::INTERVAL)]; }
		$entries[$key]['attempt'] = $now;
		$this->state->write($userId, $entries);
		try {
			$outcome = $sync();
			if ($outcome !== 'synced') {
				$wait = max(0, $now + MailSyncState::INTERVAL - time());
				return $target + ['outcome' => $outcome, 'retryable' => true, 'retryAfterSeconds' => $wait] +
					($outcome === 'partial' ? ['reason' => 'initial_batch_incomplete', 'batchLimit' => MailSyncProfile::MAX_INITIAL_BATCH]
						: ['reason' => 'mailbox_locked']);
			}
			$generation = $mailboxId === null ? null : $this->messages->mailbox($userId, $mailboxId);
			$entries[$key]['success'] = time();
			$entries[$key]['generation'] = $generation === null ? null : MailCacheGeneration::of($generation);
			$entries[$key]['attempt'] = time();
			$this->state->write($userId, $entries);
			return $target + ['outcome' => 'synced', 'retryable' => false];
		} catch (\Throwable $error) {
			$reason = MailSyncNative::failureReason($error);
			$retryable = $reason === 'connection_failed';
			$this->logger->warning('Native Mail cache synchronization failed.', ['exceptionClass' => $error::class, 'reason' => $reason]);
			return $target + ['outcome' => 'failed', 'retryable' => $retryable, 'reason' => $reason]
				+ ($retryable ? ['retryAfterSeconds' => max(0, $now + MailSyncState::INTERVAL - time())] : []);
		}
	}

	/** @param string $userId Actor. @param int $accountId Scoped owned account. @return array<string,mixed> Folder-list refresh receipt. */
	public function beforeFolders(string $userId, int $accountId): array {
		if (!$this->scope->allowsAccount($userId, $accountId)) {
			return ['outcome' => 'refused', 'retryable' => false, 'reason' => 'account_scope_required', 'message' => MailSyncMessages::treeScope()];
		}
		return $this->run($userId, 'folders', $accountId, null);
	}

	/** @param string $userId Actor. @param array<string,mixed> $arguments Search scope. @return list<array<string,mixed>> Refreshes only message caches searched. */
	public function beforeSearch(string $userId, array $arguments): array {
		$accountId = $arguments['account_id'] ?? null;
		$mailboxId = $arguments['mailbox_id'] ?? null;
		if ($mailboxId !== null || $accountId !== null) {
			return [$this->run($userId, $mailboxId === null ? 'account' : 'mailbox', $accountId, $mailboxId, false)];
		}
		$accounts = [];
		$count = 0;
		foreach ($this->accounts->accounts($userId) as $row) {
			$account = $this->accounts->ownedAccount($userId, $row['id']);
			if ($account === null) { continue; }
			$folders = $this->messages->mailboxes($userId, $account);
			if ($folders === []) { continue; }
			$count += count($folders);
			if ($count > self::MAX_FOLDERS) {
				throw new ToolFailure(MailSyncMessages::folderLimit());
			}
			$accounts[] = $row['id'];
		}
		return array_map(fn (int $id): array => $this->run($userId, 'account', $id, null, false), $accounts);
	}

	/** @param array<string,mixed> $arguments Validated arguments. @return bool True when either name requests a refresh. */
	public static function requested(array $arguments): bool {
		if (isset($arguments['sync_before'], $arguments['live']) && $arguments['sync_before'] !== $arguments['live']) {
			throw new ToolFailure(MailSyncMessages::aliases());
		}
		return (bool)($arguments['sync_before'] ?? $arguments['live'] ?? false);
	}
}
