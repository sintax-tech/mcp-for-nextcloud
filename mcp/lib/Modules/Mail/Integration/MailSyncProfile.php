<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mail\Account;
use OCA\Mail\Db\Mailbox;
use OCA\Mail\IMAP\{IMAPClientFactory, MailboxSync};
use OCA\Mail\Service\Sync\{ImapToDbSynchronizer, SyncService};
use OCP\App\IAppManager;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/** Validates the installed version, the native initial batch ceiling and each called signature. */
final class MailSyncProfile {
	public const MAX_INITIAL_BATCH = 5000;

	/** @param IAppManager $apps Native version. @param MailVersionProfile $mail6 Pinned Mail 6 profile. */
	public function __construct(private IAppManager $apps, private MailVersionProfile $mail6) {}

	/** @return string|null The compatible native path of this installation. */
	public function mode(): ?string {
		$version = $this->apps->getAppVersion('mail');
		if (!preg_match('/^5\.\d+\.\d+$/D', $version) && $version !== MailVersionProfile::VERSION) {
			return null;
		}
		try {
			$batch = (new \ReflectionClass(ImapToDbSynchronizer::class))->getConstant('MAX_NEW_MESSAGES');
			if (!is_int($batch) || $batch < 1 || $batch > self::MAX_INITIAL_BATCH
				|| !self::accepts(MailboxSync::class, 'sync', [Account::class, LoggerInterface::class, 'bool'], 'void')) {
				return null;
			}
			if ($version === MailVersionProfile::VERSION) {
				return $this->mail6->supported() && self::accepts(SyncService::class, 'syncMailbox',
					[Account::class, Mailbox::class, 'int', 'bool', '?int'], \OCA\Mail\IMAP\Sync\Response::class) ? 'mail6' : null;
			}
			if (!self::accepts(ImapToDbSynchronizer::class, 'sync',
				[Account::class, 'Horde_Imap_Client_Base', Mailbox::class, LoggerInterface::class, 'int', '?array', 'bool'], 'bool')
				|| !self::accepts(IMAPClientFactory::class, 'getClient', [Account::class], 'Horde_Imap_Client_Socket')) {
				return null;
			}
			if (self::accepts(MailboxSync::class, 'syncStats', ['Horde_Imap_Client_Socket', Mailbox::class], 'void')) { return 'client_stats'; }
			return self::accepts(MailboxSync::class, 'syncStats', [Account::class, Mailbox::class], 'void') ? 'account_stats' : null;
		} catch (\ReflectionException) {
			return null;
		}
	}

	/** @param class-string $class Native type. @param string $method Method. @param list<string> $prefix Passed parameters. @param string $return Return type. @return bool The called prefix is public and compatible. */
	private static function accepts(string $class, string $method, array $prefix, string $return): bool {
		$reflection = new ReflectionMethod($class, $method);
		return $reflection->isPublic() && !$reflection->isStatic() && !$reflection->isAbstract()
			&& (string)$reflection->getReturnType() === $return
			&& $reflection->getNumberOfRequiredParameters() <= count($prefix)
			&& array_map(static fn (\ReflectionParameter $p): string => (string)$p->getType(),
				array_slice($reflection->getParameters(), 0, count($prefix))) === $prefix;
	}
}
