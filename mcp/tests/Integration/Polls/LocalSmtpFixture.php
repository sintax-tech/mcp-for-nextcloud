<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Polls;

use OC\SystemConfig;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Assert;

/** Temporarily routes core mail to the already running disposable sink; exact presence/type/value restoration is verified afresh. */
final class LocalSmtpFixture {
	/** Test transport and a valid synthetic sender; no auth name or password is read or changed. */
	private const SETTINGS = ['mail_smtpmode' => 'smtp', 'mail_smtphost' => '127.0.0.1', 'mail_smtpport' => 2525,
		'mail_smtpsecure' => '', 'mail_smtpauth' => false, 'mail_from_address' => 'q3-polls', 'mail_domain' => 'example.com'];
	/** @var array<string,array{had:bool,value:mixed}> Only the touched keys; values remain private in memory. */
	private array $before = [];
	/** Whether restoration completed, including its independent readback. */
	private bool $restored = false;

	/** @param string $uid Owned OAuth actor, retained until after SMTP restoration. */
	private function __construct(private string $uid) {
	}

	/** @param string $uid Disposable OAuth owner. @return self Configured fixture; setup failure also restores before propagating. */
	public static function open(string $uid): self {
		Assert::assertSame('/var/www/html', getenv('NEXTCLOUD_ROOT'), 'Core SMTP setup is restricted to the official disposable cell');
		Assert::assertContains(getenv('MCP_IT_NC'), ['34', '35']);
		Assert::assertMatchesRegularExpression('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid);
		self::assertSink();
		$self = new self($uid);
		$config = Server::get(IConfig::class);
		$keys = Server::get(SystemConfig::class)->getKeys();
		foreach (self::SETTINGS as $key => $value) {
			$saved = $config->getSystemValue($key, null);
			$self->before[$key] = ['had' => in_array($key, $keys, true) && $saved !== null, 'value' => $saved];
		}
		try {
			$config->setSystemValues(self::SETTINGS);
			foreach (self::SETTINGS as $key => $value) {
				Assert::assertTrue($config->getSystemValue($key, null) === $value, 'Core SMTP fixture configuration must take effect');
			}
			return $self;
		} catch (\Throwable $error) {
			try { $self->restore(); }
			catch (\Throwable $cleanup) { self::record($cleanup); }
			throw $error;
		}
	}

	/** @return array<string,array{had:bool,digest:string}> Presence and typed value digests only; safe to return from a fresh native actor. */
	public static function proof(): array {
		$config = Server::get(IConfig::class);
		$keys = Server::get(SystemConfig::class)->getKeys();
		$out = [];
		foreach (self::SETTINGS as $key => $value) {
			$saved = $config->getSystemValue($key, null);
			// Core treats a null value as absent; both proof processes use that same effective presence.
			$out[$key] = ['had' => in_array($key, $keys, true) && $saved !== null, 'digest' => hash('sha256', serialize($saved))];
		}
		return $out;
	}

	/** @return void Every key is attempted; missing or null keys are deleted as core does, and other typed values are restored. */
	public function restore(): void {
		if ($this->restored) { return; }
		$config = Server::get(IConfig::class);
		$failure = null;
		$expected = [];
		foreach ($this->before as $key => $state) {
			$expected[$key] = ['had' => $state['had'], 'digest' => hash('sha256', serialize($state['value']))];
			try { $state['had'] ? $config->setSystemValue($key, $state['value']) : $config->deleteSystemValue($key); }
			catch (\Throwable $error) { $failure ??= $error; self::record($error); }
		}
		foreach ([self::proof(...), fn (): array => OAuthPollsFixture::run($this->uid, 'smtp-proof')] as $proof) {
			try { Assert::assertSame($expected, $proof(), 'Core SMTP presence and typed values must be restored'); }
			catch (\Throwable $error) { $failure ??= $error; self::record($error); }
		}
		// PHPUnit keeps an earlier test error when tearDown throws a normal exception, rather than a new assertion.
		if ($failure !== null) { throw new \RuntimeException('Core SMTP restoration failed; see class/code observations'); }
		$this->restored = true;
	}

	/** @return void One connection proves the existing local sink's banner and QUIT response; no listener or email is created. */
	private static function assertSink(): void {
		$socket = @stream_socket_client('tcp://127.0.0.1:2525', $errno, $error, 2);
		Assert::assertTrue(is_resource($socket), 'The existing local SMTP sink must be running; absence is a failure');
		try {
			stream_set_timeout($socket, 2);
			Assert::assertTrue(trim((string)fgets($socket)) === '220 mcp-it-sink ESMTP', 'The local listener must be the disposable MCP sink');
			fwrite($socket, "QUIT\r\n");
			Assert::assertTrue(str_starts_with((string)fgets($socket), '221 '), 'The existing sink must answer QUIT');
		} finally { fclose($socket); }
	}

	/** @param \Throwable $error Setup/teardown failure. @return void Never print previous system values or exception messages. */
	private static function record(\Throwable $error): void {
		@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 SMTP restoration] class=%s code=%s\n", $error::class, (string)$error->getCode()), FILE_APPEND);
	}
}
