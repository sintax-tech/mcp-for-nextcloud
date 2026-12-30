<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Attaching\MailDraftFiles;
use OCA\Mcp\Modules\Mail\Creation\MailDraftRequest;
use OCA\Mcp\Modules\Mail\Integration\MailAttachedDraftStore;
use OCA\Mcp\Modules\Mail\Integration\MailDraftAttachmentReceipt;
use OCA\Mcp\Modules\Mail\Integration\MailServices;
use OCA\Mcp\Modules\Mail\MailAttachmentCopies;
use OCA\Mcp\Modules\Mail\Writing\MailSaveBudget;
use OCA\Mcp\Platform\FileAccess\AttachmentFiles;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\Tools\Mail\RecordingDouble;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Mail\Integration\MailVersionProfile;
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeLocalMessage;

require_once __DIR__ . '/../../../stubs/Horde/ImapClientStubs.php';

/** Preparation, native save, verification and copy cleanup have different honest outcomes. */
final class MailAttachedDraftStoreTest extends TestCase {
	/** @var list<string> chronological effects */
	private array $effects = [];
	/** @return void An IMAP boundary failure is not described as a failed file copy. */
	public function testImapFailureBeforeSaveReportsNoSaveAndCleansCopies(): void {
		$store = $this->store(true, false);
		try {
			$store->create('alice', $this->object(['getId' => fn () => 1]), $this->object(['getName' => fn () => 'Drafts']), $this->draft());
			self::fail('Boundary failure was accepted');
		} catch (ToolFailure $error) {
			self::assertStringContainsString('before saving', $error->getMessage());
			self::assertStringContainsString('No draft was saved', $error->getMessage());
			self::assertStringNotContainsString('could not be copied', $error->getMessage());
		}
		self::assertSame(['copy', 'cleanup'], $this->effects);
	}
	/** @return void A verified draft stays verified when only removal of our temporary copy fails. */
	public function testVerifiedDraftReportsCleanupPendingWithoutSuggestingAnotherSave(): void {
		$store = $this->store(false, true);
		$receipt = $store->create('alice', $this->object(['getId' => fn () => 1]), $this->object(['getName' => fn () => 'Drafts']), $this->draft());
		self::assertTrue($receipt['attachmentsVerified']);
		self::assertTrue($receipt['cleanupPending']);
		self::assertStringContainsString('verified', $receipt['warning']);
		self::assertStringContainsString('do not repeat', $receipt['warning']);
		self::assertSame(['copy', 'save', 'cleanup'], $this->effects);
	}
	/** @return iterable<string,array{string,string,string,bool,list<string>,5?:string}> Read-back and save outcomes for Mail 6. */
	public static function profiledOutcomes(): iterable {
		$complete = ['copy', 'stage:17', 'append', 'readonly', 'body', 'attachment:2', 'cleanup'];
		yield 'verified attachment' => ['ok', 'Proof', 'Proof', true, $complete];
		yield 'verified reply with attachment' => ['ok', 'Proof', 'Proof', true,
			['copy', 'stage:17', 'append', 'readonly', 'body', 'thread:peek', 'attachment:2', 'cleanup'], '<parent@example.com>'];
		yield 'attachment is intact but the reply parent changed' => ['ok', 'Proof', 'Proof', false,
			['copy', 'stage:17', 'append', 'readonly', 'body', 'thread:peek', 'cleanup'], '<different@example.com>'];
		yield 'padded MIME subject' => ['ok', '  =?UTF-8?Q?Revis=C3=A3o?=  ', 'Revisão', true, $complete];
		yield 'mismatched subject' => ['bad-subject', 'Proof', 'Not the draft', false, ['copy', 'stage:17', 'append', 'readonly', 'body', 'cleanup']];
		yield 'attachment mismatch' => ['bad-file', 'Proof', 'Proof', false, $complete];
		yield 'new APPEND during verification' => ['new-uid', 'Proof', 'Proof', false, $complete];
		yield 'lost selection after read-back' => ['lost-selection', 'Proof', 'Proof', false, $complete];
		yield 'before APPEND' => ['before', 'Proof', 'Proof', false, ['copy', 'cleanup']];
		yield 'local staging fails before APPEND' => ['stage', 'Proof', 'Proof', false, ['copy', 'stage:17', 'cleanup']];
		yield 'APPEND answer lost' => ['append', 'Proof', 'Proof', false, ['copy', 'stage:17', 'append', 'cleanup']];
	}

	/**
	 * @param string $fault Native fault to simulate.
	 * @param string $approved Approved subject.
	 * @param string $subject Subject read back after APPEND.
	 * @param bool $success Whether every approved property is verified.
	 * @param list<string> $effects Exact call order, including the single APPEND and attachment ID.
	 * @param string|null $readParent Parent found in both IMAP thread headers, or null for a new draft.
	 * @return void
	 */
	#[DataProvider('profiledOutcomes')]
	public function testMail6AttachmentAppendAndReceipt(string $fault, string $approved, string $subject, bool $success, array $effects, ?string $readParent = null): void {
		$store = $this->store($fault === 'before', false, $fault, $subject, $readParent);
		$settings = $this->object(['isImap' => fn () => true]);
		$account = $this->object(['getId' => fn () => 1, 'getMailAccount' => fn () => $settings]);
		try {
			$draft = $this->draft($approved);
			if ($readParent !== null) {
				$draft = $draft->withThread(['inReplyTo' => '<parent@example.com>']);
			}
			$result = $store->create('alice', $account, $this->object(['getName' => fn () => 'Drafts']), $draft);
			self::assertTrue($success, 'Unverified save returned a success receipt');
			self::assertTrue($result['attachmentsVerified']);
			self::assertNull($result['uid']);
			self::assertSame(hash('sha256', 'one'), $result['attachments'][0]['sha256']);
		} catch (ToolFailure $error) {
			self::assertFalse($success, $error->getMessage());
			self::assertSame($fault !== 'before', $error instanceof UncertainWriteFailure);
		}
		self::assertSame($effects, $this->effects);
	}

	/** @return MailDraftRequest One approved attachment; no recipients need materializing in this store-level test. */
	private function draft(string $subject = 'Proof'): MailDraftRequest {
		return MailDraftRequest::from(['subject' => $subject, 'attachments' => ['/proof.pdf']])->withFiles([
			['path' => '/proof.pdf', 'name' => 'proof.pdf', 'mime' => 'application/pdf', 'size' => 3, 'fileId' => 42, 'etag' => 'v1'],
		]);
	}
	/** @param array<string,callable> $methods Test-native methods. @return object Recording native object. */
	private function object(array $methods): object { return new RecordingDouble(label: 'native', journal: new \ArrayObject(), methods: $methods); }
	/**
	 * @param bool $boundaryFails Whether the first IMAP boundary fails.
	 * @param bool $cleanupFails Whether removing the temporary copy fails.
	 * @param string|null $profileFault Native fault, or null for Mail 5.
	 * @param string $subject Subject reported by IMAP.
	 * @param string|null $readParent Reply parent reported by IMAP.
	 * @return MailAttachedDraftStore Real preparation and receipt with explicit native boundaries.
	 */
	private function store(bool $boundaryFails, bool $cleanupFails, ?string $profileFault = null, string $subject = 'Proof', ?string $readParent = null): MailAttachedDraftStore {
		$source = $this->createStub(AttachmentFiles::class); $source->method('contents')->willReturn(['one']);
		$copies = $this->createMock(MailAttachmentCopies::class);
		$copies->method('create')->willReturnCallback(function (): int { $this->effects[] = 'copy'; return 17; });
		$copies->method('verify')->willReturn(true);
		$copies->method('remove')->willReturnCallback(function () use ($cleanupFails): void {
			$this->effects[] = 'cleanup'; if ($cleanupFails) { throw new \RuntimeException('Cleanup failed'); }
		});
		$apps = $this->createStub(IAppManager::class); $apps->method('getAppVersion')->willReturn($profileFault === null ? '5.12.5' : '6.0.1');
		$grants = $this->createStub(GrantPolicy::class); $grants->method('granted')->willReturn(true);
		$files = new MailDraftFiles($grants, $source, $copies, new MailSaveBudget((new InMemoryConfig())->mock($this)), $apps);
		$services = $this->createStub(MailServices::class);
		$services->method('versionProfile')->willReturn(new MailVersionProfile($apps, static fn (): bool => true));
		$attachment = $this->object(['getId' => fn () => 17, 'getFileName' => fn () => 'proof.pdf', 'getMimeType' => fn () => 'application/pdf']);
		$content = $this->object(['getSize' => fn () => 3, 'getContent' => fn () => 'one', 'getName' => fn () => 'proof.pdf', 'getType' => fn () => 'application/pdf']);
		$services->method('attachmentService')->willReturn($this->object(['getAttachment' => fn () => [$attachment, $content]]));
		$services->method('newOutgoingMessage')->willReturn($profileFault === null
			? $this->object(array_fill_keys(['setBodyPlain', 'setBodyHtml', 'setHtml', 'setRecipients', 'setAttachments'], fn () => null))
			: new FakeLocalMessage(0, 1, $subject, '', null));
		$saved = new FakeLocalMessage(FakeLocalMessage::TYPE_DRAFT, 1, $subject, '', null);
		$services->method('draftsService')->willReturn($this->object([
			'saveMessage' => function (object $account, FakeLocalMessage $message, array $to, array $cc, array $bcc, array $attachments) use ($profileFault, $saved): object {
				$this->effects[] = 'stage:' . implode(',', array_column($attachments, 'id'));
				self::assertSame([['type' => 'local', 'id' => 17]], $attachments);
				if ($profileFault === 'stage') { throw new \RuntimeException('Local save failed'); }
				return $saved;
			},
			'sendMessage' => function (object $message, object $account) use ($saved, $profileFault): void {
				$this->effects[] = $message === $saved ? 'append' : 'wrong-record';
				if ($profileFault === 'append') { throw new \RuntimeException('Lost APPEND response'); }
			},
		]));
		$services->method('transmission')->willReturn(new class($this->effects) {
			public function __construct(private array &$effects) {}
			public function saveLocalDraft(object $account, object $local): void { $this->effects[] = 'save'; }
		});
		$statusCalls = 0;
		$fetch = $this->object(['getSize' => fn () => 100, 'getStructure' => fn () => $this->object(['getParts' => fn () => []])]);
		$client = $this->object([
			'status' => function () use (&$statusCalls, $boundaryFails, $profileFault): array {
				if ($boundaryFails) { throw new \RuntimeException('IMAP unavailable'); }
				$statusCalls++;
				$next = $statusCalls === 1 ? 10 : ($statusCalls === 3 && $profileFault === 'new-uid' ? 12 : 11);
				return ['uidnext' => $next, 'uidvalidity' => '1'];
			},
			'fetch' => fn () => $this->object(['first' => fn () => $fetch, 'offsetGet' => fn (int $id) => $id === 10 ? $fetch : null]),
			'openMailbox' => function (string $name, int $mode): void {
				$this->effects[] = $name === 'Drafts' && $mode === \Horde_Imap_Client::OPEN_READONLY ? 'readonly' : 'wrong-mode';
			},
			'currentMailbox' => fn () => $profileFault === 'lost-selection' ? null : ['mailbox' => 'Drafts'],
			'logout' => fn () => null,
		]);
		$services->method('clientFactory')->willReturn($this->object(['getClient' => fn () => $client]));
		$services->method('mailManager')->willReturn($this->object(['getImapMessage' => fn () => $this->object(['getAttachments' => fn () => [['id' => '2']]])]));
		$services->method('imapMessageMapper')->willReturn($this->object([
			'find' => function (object $session, string $folder, int $uid, string $owner, bool $withBody) use ($client, $subject): object {
				$this->effects[] = [$session, $folder, $uid, $owner, $withBody] === [$client, 'Drafts', 10, 'alice', true] ? 'body' : 'wrong-fetch';
				return $this->object(['getAttachments' => fn () => [['id' => '2']], 'getSubject' => fn () => $subject, 'getFlags' => fn () => ['draft' => true]]);
			},
			'getFullText' => function (object $session, string $folder, int $uid, string $owner, bool $decrypt) use ($client, $readParent): string {
				self::assertSame([$client, 'Drafts', 10, 'alice', false], [$session, $folder, $uid, $owner, $decrypt]);
				$this->effects[] = 'thread:peek';
				return "In-Reply-To: $readParent\r\nReferences: $readParent\r\n\r\nBody";
			},
			'getAttachment' => function (object $session, string $folder, int $uid, string $part, string $owner) use ($client, $content, $profileFault): object {
				if ($profileFault !== null) {
					$this->effects[] = [$session, $folder, $uid, $part, $owner] === [$client, 'Drafts', 10, '2', 'alice'] ? 'attachment:2' : 'wrong-attachment';
				}
				return $profileFault === 'bad-file' ? $this->object(['getContent' => fn () => 'two', 'getName' => fn () => 'proof.pdf', 'getType' => fn () => 'application/pdf']) : $content;
			},
		]));
		return new MailAttachedDraftStore($services, $files, new MailDraftAttachmentReceipt($services));
	}
}
