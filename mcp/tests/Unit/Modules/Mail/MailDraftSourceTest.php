<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\{MailDraftMime, MailDraftSource, MailServices, MailVersionProfile};
use OCA\Mcp\Modules\Mail\Presentation\MailSendDraftMessages;
use OCA\Mcp\Modules\Mail\Reading\MailBodyPreflight;
use OCA\Mcp\Tests\Unit\Tools\Mail\{FakeMailMessageApp, RecordingDouble};
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Refuses unsuitable IMAP envelopes before requesting the message source. */
final class MailDraftSourceTest extends TestCase {
	private const SENDER = 'alice@example.com';
	private const MESSAGE_ID = '<draft@example.com>';

	/** @return iterable<string,array{array<string,bool>,string}> Variants with only one failed envelope check. */
	public static function refusedEnvelopes(): iterable {
		yield 'no draft flag' => [['deleted' => false], self::SENDER];
		yield 'deleted draft' => [['draft' => true, 'deleted' => true], self::SENDER];
		yield 'sender is an alias' => [['draft' => true, 'deleted' => false], 'alias@example.com'];
	}

	/** @param array<string,bool> $flags Native flags. @param string $from Native sender. @return void */
	#[DataProvider('refusedEnvelopes')]
	public function testRejectsEnvelopeBeforeFetchingSource(array $flags, string $from): void {
		$journal = new \ArrayObject();
		$token = base64_encode('U12,V7,H34');
		$mailbox = new RecordingDouble('Mailbox', [
			'getName' => static fn (): string => 'Drafts',
			'getSyncNewToken' => static fn (): string => $token,
			'getSyncChangedToken' => static fn (): string => $token,
			'getSyncVanishedToken' => static fn (): string => $token,
		], $journal);
		$message = new RecordingDouble('Cache', [
			'getUid' => static fn (): int => 23,
			'getMessageId' => static fn (): string => self::MESSAGE_ID,
		], $journal);
		$address = new RecordingDouble('Address', ['getEmail' => static fn (): string => $from], $journal);
		$addresses = new RecordingDouble('Addresses', ['iterate' => static fn (): array => [$address]], $journal);
		$envelope = new RecordingDouble('Envelope', [
			'getFlags' => static fn (): array => $flags,
			'getMessageId' => static fn (): string => self::MESSAGE_ID,
			'getFrom' => static fn (): object => $addresses,
		], $journal);
		$account = new \stdClass();
		$client = new RecordingDouble('Client', ['logout' => static function (): void {}], $journal);
		$manager = new RecordingDouble('MailManager', ['getImapMessage' => static fn (): object => $envelope], $journal);
		$factory = new RecordingDouble('Factory', ['getClient' => static fn (): object => $client], $journal);
		$services = $this->createMock(MailServices::class);
		$services->method('versionProfile')->willReturn(new \OCA\Mcp\Modules\Mail\Integration\MailVersionProfile($this->createStub(\OCP\App\IAppManager::class)));
		$services->expects(self::once())->method('mailManager')->with('alice')->willReturn($manager);
		$services->expects(self::once())->method('clientFactory')->with('alice')->willReturn($factory);
		$preflight = $this->createMock(MailBodyPreflight::class);
		$preflight->expects(self::once())->method('uidValidity')->with($client, 'Drafts')->willReturn('7');
		$preflight->expects(self::once())->method('check')->with($client, 'Drafts', 23, self::MESSAGE_ID)->willReturn(512);

		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(MailSendDraftMessages::unavailable());
		try {
			(new MailDraftSource($services, $preflight, new MailDraftMime()))->read('alice', compact('account', 'mailbox', 'message'), self::SENDER);
		} finally {
			$calls = $journal->getArrayCopy();
			self::assertContains('Envelope::getFlags', $calls);
			self::assertSame($from !== self::SENDER, in_array('Address::getEmail', $calls, true));
			self::assertNotContains('MailManager::getSource', $calls);
			self::assertSame('Client::logout', end($calls));
		}
	}
	/** @return iterable<string,array{string,bool,bool}> Source faults and the last native reads they allow. */
	public static function profiledFailures(): iterable {
		yield 'generation after preflight' => ['preflight', false, false];
		yield 'generation after envelope' => ['envelope', true, false];
		yield 'lost selection after source' => ['session', true, true];
		yield 'generation after source' => ['generation', true, true];
		yield 'oversized source' => ['size', true, true];
	}

	/** @return void The profiled source must stop at the failed protection before decoding MIME. */
	#[DataProvider('profiledFailures')]
	public function testMail6UsesRawPeekSourceOnTheSelectedClient(string $fault, bool $finds, bool $reads): void {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('6.0.1');
		$profile = new MailVersionProfile($apps, static fn (): bool => true);
		$mail = (new FakeMailMessageApp())->withAccount(11, 'alice', 'Work', self::SENDER);
		$account = $mail->accountService('alice')->find('alice', 11);
		$journal = new \ArrayObject();
		$mailbox = new RecordingDouble('Mailbox', [
			'getName' => static fn () => 'Drafts',
			'getSyncNewToken' => static fn () => FakeMailMessageApp::syncToken('7'),
			'getSyncChangedToken' => static fn () => FakeMailMessageApp::syncToken('7'),
			'getSyncVanishedToken' => static fn () => FakeMailMessageApp::syncToken('7'),
		], $journal);
		$message = new RecordingDouble('Cache', ['getUid' => static fn () => 23, 'getMessageId' => static fn () => self::MESSAGE_ID], $journal);
		$address = new RecordingDouble('Address', ['getEmail' => static fn () => self::SENDER], $journal);
		$addresses = new RecordingDouble('Addresses', ['iterate' => static fn () => [$address]], $journal);
		$envelope = new RecordingDouble('Envelope', ['getFlags' => static fn () => ['draft' => true, 'deleted' => false],
			'getFrom' => static fn () => $addresses, 'getMessageId' => static fn () => self::MESSAGE_ID], $journal);
		$opened = $found = $rawRead = $cached = null;
		$preflightDone = false;
		$client = new RecordingDouble('Client', [
			'openMailbox' => static function (string $name, int $mode) use (&$opened): void {
				$opened = [$name, $mode];
			},
			'currentMailbox' => static function () use ($fault, &$rawRead): ?array {
				return $fault === 'session' && $rawRead !== null ? null : ['mailbox' => 'Drafts'];
			},
			'logout' => static fn () => null,
		], $journal);
		$mapper = new RecordingDouble('Mapper', [
			'find' => static function (object $session, string $folder, int $uid, string $owner, bool $body) use ($envelope, &$found): object {
				$found = [$session, $folder, $uid, $owner, $body];
				return $envelope;
			},
			'getFullText' => static function (object $session, string $folder, int $uid, string $owner, bool $decrypt) use (&$rawRead, $fault): string {
				$rawRead = [$session, $folder, $uid, $owner, $decrypt];
				return str_repeat('X', $fault === 'size' ? 513 : 512);
			},
		], $journal);
		$services = $this->createMock(MailServices::class);
		$services->method('versionProfile')->willReturn($profile);
		$services->expects(self::never())->method('mailManager');
		$services->method('imapMessageMapper')->willReturn($mapper);
		$services->method('clientFactory')->willReturn(new RecordingDouble('Factory', [
			'getClient' => static function (object $account, bool $cache) use ($client, &$cached): object {
				$cached = $cache;
				return $client;
			},
		], $journal));
		$preflight = $this->createMock(MailBodyPreflight::class);
		$preflight->method('uidValidity')->willReturnCallback(static function () use ($fault, &$preflightDone, &$found, &$rawRead): string {
			return match (true) {
				$fault === 'preflight' && $preflightDone,
				$fault === 'envelope' && $found !== null,
				$fault === 'generation' && $rawRead !== null => '8',
				default => '7',
			};
		});
		$preflight->expects(self::once())->method('check')->with($client, 'Drafts', 23, self::MESSAGE_ID, true)
			->willReturnCallback(static function () use (&$preflightDone): int { $preflightDone = true; return 512; });
		try {
			(new MailDraftSource($services, $preflight, new MailDraftMime()))->read('alice', compact('account', 'mailbox', 'message'), self::SENDER);
			self::fail('Unsafe source passed');
		} catch (ToolFailure $error) {
			self::assertSame(MailSendDraftMessages::unavailable(), $error->getMessage());
			// A parser error on the fake MIME would mask a removed size or session guard.
			self::assertSame('MailDraftSource.php', basename($error->getPrevious()?->getFile() ?? ''));
		}
		self::assertFalse($cached);
		self::assertSame(['Drafts', \Horde_Imap_Client::OPEN_READONLY], $opened);
		self::assertSame($finds ? [$client, 'Drafts', 23, 'alice', false] : null, $found);
		self::assertSame($reads ? [$client, 'Drafts', 23, 'alice', false] : null, $rawRead);
		self::assertSame('Client::logout', $journal[count($journal) - 1]);
	}

}
