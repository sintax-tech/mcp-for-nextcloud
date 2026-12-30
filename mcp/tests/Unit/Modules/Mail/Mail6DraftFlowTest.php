<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Mail\Creation\MailDraftRequest;
use OCA\Mcp\Modules\Mail\Integration\{MailDraftAppend, MailDraftStore, MailSendOutbox, MailServices, MailVersionProfile};
use OCA\Mcp\Modules\Mail\Sending\{MailSendOutcome, MailSendRequest};
use OCA\Mcp\Tests\Unit\Tools\Mail\{FakeLocalMessage, FakeMailMessageApp, RecordingDouble};
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercises the exact Mail 6 draft and transmission contracts without an SMTP or IMAP server. */
final class Mail6DraftFlowTest extends TestCase {
	/** @return iterable<string,array{int,bool,bool}> Post-APPEND status, draft flag and certainty. */
	public static function receipts(): iterable {
		yield 'no native UID, confirmed by read-back' => [11, true, true];
		yield 'APPEND missing' => [10, true, false];
		yield 'multiple new UIDs' => [12, true, false];
		yield 'candidate is not a draft' => [11, false, false];
	}

	/** @param int $next UIDNEXT after native save. @param bool $draftFlag Server flag. @param bool $verified Expected outcome. */
	#[DataProvider('receipts')]
	public function testCreateDraftVerifiesTheNativeAppend(int $next, bool $draftFlag, bool $verified): void {
		$journal = new \ArrayObject();
		$fixture = $this->accountFixture();
		$account = $fixture->accountService('alice')->find('alice', 11);
		$services = $this->createMock(MailServices::class);
		$services->method('versionProfile')->willReturn($fixture->versionProfile());
		$services->expects(self::never())->method('transmission');
		$services->expects(self::never())->method('outboxService');
		$services->expects(self::never())->method('mailManager');
		$local = new FakeLocalMessage(0, 11, 'Example', 'Body', null);
		$services->method('newOutgoingMessage')->willReturn($local);
		$sent = false;
		$staged = clone $local;
		$drafts = new RecordingDouble('DraftsService', [
			'saveMessage' => static function (object $owner, FakeLocalMessage $message, array $to, array $cc, array $bcc, array $files) use ($account, $staged): object {
				self::assertSame($account, $owner);
				self::assertSame(FakeLocalMessage::TYPE_DRAFT, $message->type);
				self::assertTrue($message->failed);
				self::assertSame([[], [], [['email' => 'blind@example.com', 'label' => 'blind@example.com']], []], [$to, $cc, $bcc, $files]);
				return $staged;
			},
			'sendMessage' => static function (FakeLocalMessage $message, object $owner) use ($account, $staged, &$sent): void {
				self::assertSame($account, $owner);
				self::assertSame($staged, $message);
				$sent = true;
			},
		], $journal);
		$services->method('draftsService')->willReturn($drafts);
		$fetch = new RecordingDouble('Fetch', ['getSize' => static fn (): int => 100, 'getStructure' => static fn (): object =>
			new RecordingDouble('Structure', ['getParts' => static fn (): array => []], $journal)], $journal);
		$results = new RecordingDouble('Results', ['offsetGet' => static function (int $uid) use ($fetch): object {
			self::assertSame(10, $uid);
			return $fetch;
		}], $journal);
		$client = new RecordingDouble('Client', [
			'status' => static function () use (&$sent, $next): array {
				return ['uidvalidity' => 7, 'uidnext' => $sent ? $next : 10];
			},
			'openMailbox' => static fn () => null, 'fetch' => static fn () => $results,
			'currentMailbox' => static fn (): array => ['mailbox' => 'Drafts'],
			'logout' => static fn () => null,
		], $journal);
		$services->method('clientFactory')->willReturn(new RecordingDouble('Factory', [
			'getClient' => static function (object $owner, bool $cache) use ($account, $client): object {
				self::assertSame($account, $owner);
				self::assertFalse($cache);
				return $client;
			},
		], $journal));
		$services->method('imapMessageMapper')->willReturn(new RecordingDouble('Mapper', [
			'find' => static function (object $session, string $folder, int $uid, string $owner, bool $body) use ($client, $draftFlag, $journal): object {
				self::assertSame([$client, 'Drafts', 10, 'alice', false], [$session, $folder, $uid, $owner, $body]);
				return new RecordingDouble('Message', ['getFlags' => static fn () => ['draft' => $draftFlag],
					'getSubject' => static fn () => 'Example'], $journal);
			},
		], $journal));
		$draft = MailDraftRequest::from(['subject' => 'Example', 'body' => 'Body', 'bcc' => ['blind@example.com']]);
		$mailbox = new RecordingDouble('Mailbox', ['getName' => static fn () => 'Drafts'], $journal);
		try {
			self::assertNull((new MailDraftStore($services))->create('alice', $account, $draft, $mailbox));
			self::assertTrue($verified);
		} catch (UncertainWriteFailure) {
			self::assertFalse($verified);
		}
		self::assertSame(['DraftsService::saveMessage', 'DraftsService::sendMessage'],
			array_values(array_filter($journal->getArrayCopy(), static fn (string $call): bool => str_starts_with($call, 'DraftsService::'))));
	}

	/** @return void Save HTML and attachment IDs in the native draft, using the object returned for APPEND. */
	public function testHtmlDraftStagesFilesBeforeAppend(): void {
		$journal = new \ArrayObject();
		$mail = $this->accountFixture();
		$account = $mail->accountService('alice')->find('alice', 11);
		$services = $this->createStub(MailServices::class);
		$local = new FakeLocalMessage(0, 11, 'Example', '<p>Body</p>', null);
		$local->plain = 'Must not appear in the HTML draft';
		$services->method('newOutgoingMessage')->willReturn($local);
		$services->method('draftsService')->willReturn(new RecordingDouble('DraftsService', [
			'saveMessage' => static function (object $owner, FakeLocalMessage $message, array $to, array $cc, array $bcc, array $files): object {
				self::assertSame([true, null, '<p>Body</p>', [['type' => 'local', 'id' => 42]]], [$message->html, $message->plain, $message->htmlBody, $files]);
				return $message;
			},
			'sendMessage' => static fn () => null,
		], $journal));
		(new MailDraftAppend($services))->append('alice', $account, MailDraftRequest::from(['html' => true, 'body' => '<p>Body</p>']), [42]);
		self::assertSame(['DraftsService::saveMessage', 'DraftsService::sendMessage'], $journal->getArrayCopy());
	}

	/** @return void The Outbox carries the parent and Bcc and reports SMTP acceptance with no Sent copy. */
	public function testReplyPreservesParentAndPartialOutcome(): void {
		$mail = $this->accountFixture();
		$mail->sendOutcome = ['status' => 11, 'built' => true];
		$account = $mail->accountService('alice')->find('alice', 11);
		$request = MailSendRequest::from(['to' => ['desk@example.com'], 'bcc' => ['blind@example.com'], 'subject' => 'Re: Example', 'body' => 'Body']);
		$result = (new MailSendOutbox($mail))->send('alice', $account, $request, '<parent@example.com>');
		self::assertSame('<parent@example.com>', $mail->outbox[0]['inReplyToMessageId']);
		self::assertSame([['email' => 'blind@example.com', 'label' => 'blind@example.com']], $mail->outbox[0]['bcc']);
		$statuses = $mail->localMessageStatuses('alice', MailSendOutcome::STATUSES);
		$receipt = MailSendOutcome::of($result, $statuses);
		self::assertSame([true, false], [$receipt['sent'], $receipt['copiedToSent']]);
		self::assertSame(['outbox:save', 'outbox:send'], array_values(array_filter($mail->journal->getArrayCopy(),
			static fn (string $call): bool => str_starts_with($call, 'outbox:'))));
	}

	/** @return void The configured skip is an ordinary successful SMTP receipt. */
	public function testReplyWithSentCopyDisabled(): void {
		$mail = $this->accountFixture();
		$mail->accountSettings[11]['saveSentCopy'] = false;
		$mail->sendOutcome = ['status' => 12, 'built' => true];
		$account = $mail->accountService('alice')->find('alice', 11);
		$request = MailSendRequest::from(['to' => ['desk@example.com'], 'body' => 'Body']);
		$result = (new MailSendOutbox($mail))->send('alice', $account, $request, '<parent@example.com>');
		$receipt = MailSendOutcome::of($result, $mail->localMessageStatuses('alice', MailSendOutcome::STATUSES));
		self::assertSame(['sent', true, false], [$receipt['outcome'], $receipt['sent'], $receipt['copiedToSent']]);
		self::assertSame(\OCA\Mcp\Modules\Mail\Presentation\MailSendMessages::sentWithoutCopy(), $receipt['message']);
		self::assertArrayHasKey('messageIdHeader', $receipt);
		self::assertArrayNotHasKey('outboxId', $receipt);
	}

	/** @return void A JMAP account can neither stage an Outbox message nor obtain a draft plan. */
	public function testJmapStopsOutboxBeforeStagingAndDraftBeforeFolderLookup(): void {
		$mail = $this->accountFixture();
		$mail->accountSettings[11]['imap'] = false;
		$account = $mail->accountService('alice')->find('alice', 11);
		$request = MailSendRequest::from(['to' => ['desk@example.com'], 'body' => 'Body']);
		try {
			(new MailSendOutbox($mail))->stage('alice', $account, $request);
			self::fail('Outbox staging proceeded');
		} catch (\OCA\Mcp\Mcp\Tools\Results\ToolFailure $e) {
			self::assertSame(\OCA\Mcp\Modules\Mail\Presentation\MailMessages::jmapUnsupported(), $e->getMessage());
		}
		self::assertSame([], $mail->outbox);
		$draft = new \OCA\Mcp\Modules\Mail\Creation\MailDraftAccount(
			new \OCA\Mcp\Modules\Mail\Integration\MailGateway($mail),
			new \OCA\Mcp\Modules\Mail\Creation\MailDraftFolder(new \OCA\Mcp\Modules\Mail\Integration\MailMessageGateway($mail)),
			$mail->versionProfile(),
		);
		$this->expectExceptionMessage(\OCA\Mcp\Modules\Mail\Presentation\MailMessages::jmapUnsupported());
		$draft->resolve('alice', 11);
	}

	/** @return FakeMailMessageApp IMAP account with the verified Mail 6 contract. */
	private function accountFixture(): FakeMailMessageApp {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('6.0.1');
		$mail = (new FakeMailMessageApp())->withAccount(11, 'alice', 'Work', 'alice@example.com');
		$mail->profile = new MailVersionProfile($apps, static fn (): bool => true);
		return $mail;
	}
}
