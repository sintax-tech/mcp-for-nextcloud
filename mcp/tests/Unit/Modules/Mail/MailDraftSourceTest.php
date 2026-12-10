<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\{MailDraftMime, MailDraftSource, MailServices};
use OCA\Mcp\Modules\Mail\Presentation\MailSendDraftMessages;
use OCA\Mcp\Modules\Mail\Reading\MailBodyPreflight;
use OCA\Mcp\Tests\Unit\Tools\Mail\RecordingDouble;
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
}
