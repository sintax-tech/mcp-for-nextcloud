<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mail\IMAP\MailboxSync;
use OCA\Mail\Exception\{IncompleteSyncException, MailboxLockedException};
use OCA\Mail\Service\Sync\{ImapToDbSynchronizer, SyncService};
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use Psr\Log\LoggerInterface;
use Psr\Container\ContainerInterface;

/** Resolves the native Mail synchronization services after selecting the installed IMAP profile. */
class MailSyncNative {
	/** @param MailServices $services Native Mail services. @param ContainerInterface $container Native services. @param LoggerInterface $logger Logger supplied to native folder sync. */
	public function __construct(private MailServices $services, private ContainerInterface $container, private LoggerInterface $logger, private MailSyncProfile $profile) {}

	/** @param string $userId Actor. @param object $account Owned account. @return void Verifies the native profile before any sync. */
	public function admit(string $userId, object $account): void {
		if (!$this->services->isEnabledFor($userId)) { throw new MailUnavailableException(); }
		$this->services->versionProfile()->forImap($account);
		if ($this->profile->mode() === null) { throw new MailUnavailableException(); }
	}

	/** @param string $userId Actor. @param object $account Owned account. @return string Native outcome. */
	public function folders(string $userId, object $account): string {
		$this->container->get(MailboxSync::class)->sync($account, $this->logger, true);
		return 'synced';
	}

	/** @param string $userId Actor. @param object $account Owned account. @param object $mailbox Owned folder. @return string Native outcome. */
	public function mailbox(string $userId, object $account, object $mailbox): string {
		try {
			$criteria = \Horde_Imap_Client::SYNC_NEWMSGSUIDS | \Horde_Imap_Client::SYNC_FLAGSUIDS | \Horde_Imap_Client::SYNC_VANISHEDUIDS;
			$mode = $this->profile->mode();
			if ($mode === 'mail6') {
				$this->container->get(SyncService::class)->syncMailbox($account, $mailbox, $criteria, false, null);
			} elseif ($mode !== null) {
				$this->legacyMailbox($userId, $account, $mailbox, $criteria, $mode);
			} else {
				throw new MailUnavailableException();
			}
		} catch (MailboxLockedException) {
			return 'conflict';
		} catch (IncompleteSyncException) {
			$this->logger->info('Mail cache synchronization finished a partial batch.');
			return 'partial';
		}
		return 'synced';
	}

	/** @param string $userId Actor. @param object $account Owned account. @param object $mailbox Owned folder. @param int $criteria Native sync flags. @param string $mode Legacy stats shape. @return void */
	private function legacyMailbox(string $userId, object $account, object $mailbox, int $criteria, string $mode): void {
		$client = $this->services->clientFactory($userId)->getClient($account);
		try {
			// Native sync starts a bounded initial batch if the tokens are missing. Passing force would reset an existing cache's tokens.
			$this->container->get(ImapToDbSynchronizer::class)->sync($account, $client, $mailbox, $this->logger, $criteria, null, false);
			$this->container->get(MailboxSync::class)->syncStats($mode === 'account_stats' ? $account : $client, $mailbox);
		} finally {
			MailFlagSession::logout($client);
		}
	}

	/** @param \Throwable $error Native failure, possibly wrapped. @return string Client-safe reason, independent of the native message. */
	public static function failureReason(\Throwable $error): string {
		do {
			if ($error instanceof \Horde_Imap_Client_Exception) {
				return match ($error->getCode()) {
					\Horde_Imap_Client_Exception::LOGIN_AUTHENTICATIONFAILED,
					\Horde_Imap_Client_Exception::LOGIN_AUTHORIZATIONFAILED,
					\Horde_Imap_Client_Exception::LOGIN_EXPIRED => 'authentication_refused',
					\Horde_Imap_Client_Exception::LOGIN_UNAVAILABLE,
					\Horde_Imap_Client_Exception::SERVER_CONNECT,
					\Horde_Imap_Client_Exception::DISCONNECT,
					\Horde_Imap_Client_Exception::SERVER_READERROR,
					\Horde_Imap_Client_Exception::SERVER_WRITEERROR,
					\Horde_Imap_Client_Exception::SERVER_READTIMEOUT => 'connection_failed',
					default => 'native_sync_failed',
				};
			}
			$error = $error->getPrevious();
		} while ($error !== null);
		return 'native_sync_failed';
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
