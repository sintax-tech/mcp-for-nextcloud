<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mail\Db\MailAccount;
use OCA\Mail\Service\AccountService;
use OCA\Mail\Service\Classification\ClassificationSettingsService;
use OCP\App\IAppManager;
use OCP\Security\ICrypto;
use OCP\Server;
use PHPUnit\Framework\Assert;
use RuntimeException;

/**
 * Native Mail account and private IMAP namespace for one disposable OAuth user.
 * Reads Alice's synthetic corpus read-only (EXAMINE/BODY.PEEK) only when messages:true;
 * never changes her mailbox, account or password.
 */
final class OAuthMailFixture {
	/** @var int|null Native account created by this fixture. */
	private ?int $account = null;
	/** @var ImapProbe|null Independent native mailbox observer, kept only in memory. */
	private ?ImapProbe $probe = null;

	/** @param string $uid Fresh OAuthAccountTestCase actor, never a shared seeded account. */
	public function __construct(private string $uid) {
		if (preg_match('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid) !== 1) {
			throw new RuntimeException('Mail OAuth fixture requires a disposable OAuth actor');
		}
	}

	/**
	 * Uses the pinned Mail 5.12.5 account entity/service, like create-imap, with the cell's existing private IMAP/sink.
	 * @param bool $messages Seed copies of the existing synthetic message/attachment corpus before synchronization.
	 * @return int Native account id; account synchronization follows the existing Mail cell sequence.
	 */
	public function seed(bool $messages = false): int {
		Assert::assertSame('1', getenv('MCP_IT_WITH_MAIL'), 'Requires an explicitly provisioned disposable Mail cell');
		$apps = Server::get(IAppManager::class);
		Assert::assertTrue($apps->isEnabledForAnyone('mail'));
		$apps->loadApp('mail');
		$service = Server::get(AccountService::class);
		Assert::assertTrue(count($service->findByUserId($this->uid)) === 0, 'Fresh OAuth actor must have no Mail account');
		$host = (string)getenv('MCP_IT_IMAP_HOST');
		$port = (int)getenv('MCP_IT_IMAP_PORT');
		$password = (string)getenv('MCP_IT_IMAP_PASSWORD');
		$this->probe = new ImapProbe($host, $port, $this->uid, $password);
		$before = $this->probe->state();
		foreach (['Drafts', 'Sent', 'Archive'] as $folder) {
			if (!isset($before[$folder])) {
				$this->probe->create($folder);
			}
		}
		$account = new MailAccount();
		$account->setUserId($this->uid);
		$account->setName('Q3 disposable Mail');
		$account->setEmail($this->uid . '@example.com');
		$account->setAuthMethod('password');
		$account->setInboundHost($host);
		$account->setInboundPort($port);
		$account->setInboundSslMode('none');
		$account->setInboundUser($this->uid);
		$account->setInboundPassword(Server::get(ICrypto::class)->encrypt($password));
		$account->setOutboundHost('127.0.0.1');
		$account->setOutboundPort(2525);
		$account->setOutboundSslMode('none');
		$account->setOutboundUser($this->uid);
		$account->setOutboundPassword(Server::get(ICrypto::class)->encrypt($password));
		$account->setClassificationEnabled(Server::get(ClassificationSettingsService::class)->isClassificationEnabledByDefault());
		$this->account = (int)$service->save($account)->getId();
		if ($messages) {
			OAuthMailCorpus::seed($this->uid, $this->account, $this->probe);
		}
		$this->command([PHP_BINARY, getenv('NEXTCLOUD_ROOT') . '/occ', 'mail:account:sync', (string)$this->account]);
		$this->command([PHP_BINARY, dirname(__DIR__) . '/ci/mail/enable-background-sync.php', (string)$this->account]);
		$this->command([PHP_BINARY, getenv('NEXTCLOUD_ROOT') . '/occ', 'mail:account:sync', (string)$this->account]);
		return $this->account;
	}

	/** @return ImapProbe Independent EXAMINE/BODY.PEEK observer; close() owns its lifetime. */
	public function imap(): ImapProbe {
		return $this->probe ?? throw new RuntimeException('Mail fixture has not been seeded');
	}

	/** @return void Delete this native account and its private non-INBOX folders; the cell owns the IMAP home/container. */
	public function close(): void {
		try {
			if ($this->account !== null) {
				Server::get(AccountService::class)->delete($this->uid, $this->account);
				$this->account = null;
				Assert::assertTrue(count(Server::get(AccountService::class)->findByUserId($this->uid)) === 0, 'Fixture account removed natively');
			}
		} finally {
			if ($this->probe !== null) {
				try {
					$folders = array_keys($this->probe->state());
					rsort($folders);
					foreach ($folders as $folder) {
						if (strtoupper($folder) !== 'INBOX') {
							$this->probe->delete($folder);
						}
					}
				} finally {
					$this->probe->close();
					$this->probe = null;
				}
			}
		}
	}

	/** @param list<string> $command Existing native provisioning command. @return void Fail without dumping credentials or command output. */
	private function command(array $command): void {
		$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
		if (!is_resource($process) || proc_close($process) !== 0) {
			throw new RuntimeException('Native Mail fixture provisioning failed');
		}
	}
}
