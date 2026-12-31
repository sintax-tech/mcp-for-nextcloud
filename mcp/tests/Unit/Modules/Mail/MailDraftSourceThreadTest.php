<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\ResourceScope\ScopeReader;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\{MailDraftMime, MailGateway, MailMessageGateway, MailServices, MailVersionProfile, ScopedMailMessageGateway};
use OCA\Mcp\Modules\Mail\Locating\{MailMessageLocator, MailResourceScope};
use OCA\Mcp\Modules\Mail\MailRegistration;
use OCA\Mcp\Modules\Mail\Presentation\{MailDraftMessages, MailSendDraftMessages};
use OCA\Mcp\Modules\Mail\Reading\MailBodyPreflight;
use OCA\Mcp\Modules\Mail\Sending\MailDraftSnapshot;
use OCA\Mcp\Tests\Unit\Tools\Mail\{FakeMailMessageApp, RecordingDouble};
use OCP\App\IAppManager;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Reads a native-shaped draft through the registered source, MIME decoder and scoped original locator. */
final class MailDraftSourceThreadTest extends TestCase {
	private const SENDER = 'alice@example.com';
	private const PARENT = '<parent@example.com>';
	private const DRAFT_ID = 23;

	/** @return iterable<string,array{string,bool}> Successful reads and refusals in each native profile. */
	public static function originalCases(): iterable {
		yield 'original admitted' => ['valid', true];
		yield 'original outside scope' => ['scope', true];
		yield 'original owned by another account' => ['account', true];
		yield 'draft is its own original' => ['self', true];
		yield 'no candidates for original' => ['missing', true];
		yield 'candidate has a different Message-ID' => ['different', true];
		yield 'legacy native reader cannot take a thread' => ['valid', false];
	}

	/**
	 * @param string $candidate Identity or scope condition of the cached original.
	 * @param bool $profiled Whether the raw source comes from the Mail 6.0.1 adapter.
	 * @return void The native snapshot preserves the parent only when both profile and original are admitted.
	 */
	#[DataProvider('originalCases')]
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testRegisteredReaderValidatesTheOriginalAndPreservesTheParent(string $candidate, bool $profiled): void {
		require_once __DIR__ . '/../../../stubs/Horde/DraftMimeStubs.php';
		require_once __DIR__ . '/../../../stubs/Horde/ImapClientStubs.php';
		$app = (new FakeMailMessageApp())->withAccount(11, 'alice', 'Work', self::SENDER)
			->withAccount(22, 'alice', 'Other', 'other@example.com');
		$app->withFolder(11, ['id' => 9, 'name' => 'Drafts'])->withFolder(11, ['id' => 10, 'name' => 'Inbox'])
			->withFolder(22, ['id' => 20, 'name' => 'Other Inbox']);
		$draftHeader = $candidate === 'self' ? self::PARENT : '<draft@example.com>';
		$app->withMessage(9, ['id' => self::DRAFT_ID, 'messageId' => $draftHeader]);
		$app->withMessage($candidate === 'account' ? 20 : 10, ['id' => 51,
			'messageId' => $candidate === 'different' ? '<wrong@example.com>' : self::PARENT]);
		$accounts = new MailGateway($app);
		$native = new MailMessageGateway($app);
		$account = $accounts->ownedAccount('alice', 11);
		$mailbox = $native->mailbox('alice', 9);
		$message = $native->message('alice', self::DRAFT_ID);
		$originals = match ($candidate) {
			'missing' => [],
			'self' => [$message],
			default => [$native->message('alice', 51)],
		};
		$scope = $this->createStub(ScopeReader::class);
		$scope->method('inScope')->willReturnCallback(static fn (string $user, string $module, string $id): bool =>
			$candidate !== 'scope' || $id === 'mailbox:11:9');
		$locator = new MailMessageLocator($accounts, new ScopedMailMessageGateway($native, $accounts, new MailResourceScope($scope)));

		$raw = "Message-ID: $draftHeader\r\nIn-Reply-To: " . self::PARENT . "\r\nReferences: " . self::PARENT
			. "\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nApproved body";
		$journal = new \ArrayObject();
		$address = new RecordingDouble('Address', ['getEmail' => static fn () => self::SENDER], $journal);
		$sender = new RecordingDouble('Sender', ['iterate' => static fn () => [$address]], $journal);
		$empty = new RecordingDouble('Recipients', ['iterate' => static fn () => []], $journal);
		$envelope = new RecordingDouble('Envelope', [
			'getFlags' => static fn () => ['draft' => true, 'deleted' => false],
			'getMessageId' => static fn () => $draftHeader, 'getFrom' => static fn () => $sender,
			'getTo' => static fn () => $empty, 'getCC' => static fn () => $empty, 'getBCC' => static fn () => $empty,
			'getSubject' => static fn () => 'Draft',
		], $journal);
		$client = new RecordingDouble('Client', [
			'openMailbox' => static fn () => null, 'currentMailbox' => static fn () => ['mailbox' => 'Drafts'],
			'logout' => static fn () => null,
		], $journal);

		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn($profiled ? '6.0.1' : '5.12.5');
		$services = $this->createMock(MailServices::class);
		$services->method('versionProfile')->willReturn(new MailVersionProfile($apps, static fn (): bool => true));
		$services->method('clientFactory')->willReturn(new RecordingDouble('Factory', [
			'getClient' => static fn () => $client,
		], $journal));
		$services->expects($profiled ? self::once() : self::never())->method('imapMessageMapper')->with('alice')->willReturn(
			new RecordingDouble('IMAP mapper', ['find' => static fn () => $envelope, 'getFullText' => static fn () => $raw], $journal));
		$services->expects($profiled ? self::never() : self::once())->method('mailManager')->with('alice')->willReturn(
			new RecordingDouble('Mail manager', ['getImapMessage' => static fn () => $envelope, 'getSource' => static fn () => $raw], $journal));
		$services->expects($profiled ? self::once() : self::never())->method('messageMapper')->with('alice')->willReturn(
			new RecordingDouble('Cached messages', [
				'findByMessageId' => static function (object $actual, string $header) use ($account, $originals): array {
					self::assertSame([$account, self::PARENT], [$actual, $header]);
					return $originals;
				},
			], $journal));
		$preflight = $this->createMock(MailBodyPreflight::class);
		$preflight->method('uidValidity')->willReturn('7');
		$preflight->expects(self::once())->method('check')->with($client, 'Drafts', self::DRAFT_ID, $draftHeader, $profiled)->willReturn(512);
		$reader = $this->registeredReader($services, $preflight, $locator);

		if (!$profiled || $candidate !== 'valid') {
			$this->expectException(ToolFailure::class);
			$this->expectExceptionMessage($profiled ? MailSendDraftMessages::originalUnavailable() : MailDraftMessages::threadUnsupported());
			$reader->read('alice', compact('account', 'mailbox', 'message'), self::SENDER);
			return;
		}
		$snapshot = $reader->read('alice', compact('account', 'mailbox', 'message'), self::SENDER);
		self::assertSame(self::PARENT, $snapshot['inReplyTo']);
		self::assertSame('Approved body', $snapshot['fields']['body']);
		self::assertSame(hash('sha256', $raw), $snapshot['digest']);
	}

	/**
	 * @param MailServices $services Native mailbox and MIME inputs.
	 * @param MailBodyPreflight $preflight UID and size boundary.
	 * @param MailMessageLocator $locator Scoped original lookup.
	 * @return MailDraftSnapshot Reader from the production module registration.
	 */
	private function registeredReader(MailServices $services, MailBodyPreflight $preflight, MailMessageLocator $locator): MailDraftSnapshot {
		$registrations = [];
		$context = $this->createStub(IRegistrationContext::class);
		$context->method('registerService')->willReturnCallback(static function (string $id, callable $factory) use (&$registrations): void {
			$registrations[$id] = $factory;
		});
		(new MailRegistration())->register($context);
		$servicesByClass = [MailServices::class => $services, MailBodyPreflight::class => $preflight,
			MailDraftMime::class => new MailDraftMime(), MailMessageLocator::class => $locator];
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id): object => $servicesByClass[$id]);
		return $registrations[MailDraftSnapshot::class]($container);
	}
}
