<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mail\IMAP\MailboxSync;
use OCA\Mail\Exception\MailboxLockedException;
use OCA\Mail\Service\Sync\SyncService;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use Psr\Log\LoggerInterface;
use Psr\Container\ContainerInterface;

/** Resolves the native Mail synchronization services after selecting the installed IMAP profile. */
class MailSyncNative {
	/** @param MailServices $services Native Mail services. @param ContainerInterface $container Native services. @param LoggerInterface $logger Logger supplied to native folder sync. */
	public function __construct(private MailServices $services, private ContainerInterface $container, private LoggerInterface $logger) {}

	/** @param string $userId Actor. @param object $account Owned account. @return void Verifies the native profile before any sync. */
	public function admit(string $userId, object $account): void {
		if (!$this->services->isEnabledFor($userId)) { throw new MailUnavailableException(); }
		$modern = $this->services->versionProfile()->forImap($account);
		// Both releases share the called prefix. Mail 6 adds the optional threaded parameter.
		$signature = [\OCA\Mail\Account::class, \OCA\Mail\Db\Mailbox::class, 'int', 'bool', '?int'];
		try {
			$messages = new \ReflectionMethod(SyncService::class, 'syncMailbox');
			$folders = new \ReflectionMethod(MailboxSync::class, 'sync');
			if (!$messages->isPublic() || $messages->isStatic() || !$folders->isPublic() || $folders->isStatic()
				|| $messages->getNumberOfParameters() !== ($modern ? 9 : 8)
				|| array_map(static fn (\ReflectionParameter $p): string => (string)$p->getType(), array_slice($messages->getParameters(), 0, 5)) !== $signature
				|| $messages->getNumberOfRequiredParameters() !== 5
				|| array_map(static fn (\ReflectionParameter $p): string => (string)$p->getType(), $folders->getParameters()) !== [\OCA\Mail\Account::class, LoggerInterface::class, 'bool', '?Horde_Imap_Client_Socket']
				|| $folders->getNumberOfRequiredParameters() !== 2) {
				throw new MailUnavailableException();
			}
		} catch (\ReflectionException) {
			throw new MailUnavailableException();
		}
	}

	/** @param string $userId Actor. @param object $account Owned account. @return void Refreshes the native tree. */
	public function folders(string $userId, object $account): void {
		$this->container->get(MailboxSync::class)->sync($account, $this->logger, true);
	}

	/** @param string $userId Actor. @param object $account Owned account. @param object $mailbox Owned folder. @return bool False when Mail refuses a locked folder. */
	public function mailbox(string $userId, object $account, object $mailbox): bool {
		try {
			$this->container->get(SyncService::class)->syncMailbox($account, $mailbox,
				\Horde_Imap_Client::SYNC_NEWMSGSUIDS | \Horde_Imap_Client::SYNC_FLAGSUIDS | \Horde_Imap_Client::SYNC_VANISHEDUIDS, false, null);
		} catch (MailboxLockedException) {
			return false;
		}
		return true;
	}

	/** @param string $userId Actor. @return array<int,list<int>> Owned accounts and actual cached folder IDs, used only to prune state. */
	public function inventory(string $userId): array {
		$inventory = [];
		foreach ($this->services->accountService($userId)->findByUserId($userId) as $account) {
			if ((string)$account->getUserId() !== $userId) { continue; }
			$inventory[(int)$account->getId()] = array_map(static fn (object $folder): int => (int)$folder->getId(),
				$this->services->mailboxMapper($userId)->findAll($account));
		}
		return $inventory;
	}
}
