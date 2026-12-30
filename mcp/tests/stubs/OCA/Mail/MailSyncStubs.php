<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Loaded only in isolated tests of the Mail sync boundary.

namespace {
	class Horde_Imap_Client_Base {}
	class Horde_Imap_Client_Socket extends Horde_Imap_Client_Base {
		public function logout(): void {}
	}
}

namespace OCA\Mail {
	class Account {
		public function getMailAccount(): self { return $this; }
		public function isImap(): bool { return true; }
	}
}

namespace OCA\Mail\Db {
	class Mailbox {}
}

namespace OCA\Mail\Exception {
	class IncompleteSyncException extends \RuntimeException {}
	class MailboxLockedException extends \RuntimeException {}
}

namespace OCA\Mail\IMAP {
	use OCA\Mail\Account;
	use OCA\Mail\Db\Mailbox;
	use Psr\Log\LoggerInterface;

	class IMAPClientFactory {
		public function getClient(Account $account, bool $useCache = true): \Horde_Imap_Client_Socket {
			throw new \LogicException('A sync test must supply a client');
		}
	}

	class MailboxSync {
		public function sync(Account $account, LoggerInterface $logger, bool $force = false): void {}
		public function syncStats(\Horde_Imap_Client_Socket $client, Mailbox $mailbox): void {}
	}
}

namespace OCA\Mail\IMAP\Sync {
	class Response {}
}

namespace OCA\Mail\Service\Sync {
	use OCA\Mail\Account;
	use OCA\Mail\Db\Mailbox;
	use OCA\Mail\IMAP\Sync\Response;
	use Psr\Log\LoggerInterface;

	class ImapToDbSynchronizer {
		public const MAX_NEW_MESSAGES = \MCP_TEST_MAIL_INITIAL_BATCH;

		public function sync(Account $account, \Horde_Imap_Client_Base $client, Mailbox $mailbox, LoggerInterface $logger,
			int $criteria = 7, ?array $knownUids = null, bool $force = false, bool $batchSync = false): bool {
			throw new \LogicException('A sync test must configure the synchronizer');
		}
	}

	class SyncService {
		public function syncMailbox(Account $account, Mailbox $mailbox, int $criteria, bool $partialOnly, ?int $lastMessageTimestamp,
			?array $knownIds = null, string $sortOrder = 'DESC', ?string $filter = null, bool $threaded = false): Response {
			throw new \LogicException('A sync test must configure the sync service');
		}
	}
}
