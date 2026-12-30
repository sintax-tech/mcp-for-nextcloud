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
	/** @return MailDraftRequest One approved attachment; no recipients need materializing in this store-level test. */
	private function draft(): MailDraftRequest {
		return MailDraftRequest::from(['subject' => 'Proof', 'attachments' => ['/proof.pdf']])->withFiles([
			['path' => '/proof.pdf', 'name' => 'proof.pdf', 'mime' => 'application/pdf', 'size' => 3, 'fileId' => 42, 'etag' => 'v1'],
		]);
	}
	/** @param array<string,callable> $methods Test-native methods. @return object Recording native object. */
	private function object(array $methods): object { return new RecordingDouble(label: 'native', journal: new \ArrayObject(), methods: $methods); }
	/** @return MailAttachedDraftStore Real preparation, save coordination and receipt with explicit native boundaries. */
	private function store(bool $boundaryFails, bool $cleanupFails): MailAttachedDraftStore {
		$source = $this->createStub(AttachmentFiles::class); $source->method('contents')->willReturn(['one']);
		$copies = $this->createMock(MailAttachmentCopies::class);
		$copies->method('create')->willReturnCallback(function (): int { $this->effects[] = 'copy'; return 17; });
		$copies->method('verify')->willReturn(true);
		$copies->method('remove')->willReturnCallback(function () use ($cleanupFails): void {
			$this->effects[] = 'cleanup'; if ($cleanupFails) { throw new \RuntimeException('Cleanup failed'); }
		});
		$apps = $this->createStub(IAppManager::class); $apps->method('getAppVersion')->willReturn('5.12.5');
		$grants = $this->createStub(GrantPolicy::class); $grants->method('granted')->willReturn(true);
		$files = new MailDraftFiles($grants, $source, $copies, new MailSaveBudget((new InMemoryConfig())->mock($this)), $apps);
		$services = $this->createStub(MailServices::class);
		$services->method('versionProfile')->willReturn(new \OCA\Mcp\Modules\Mail\Integration\MailVersionProfile($this->createStub(\OCP\App\IAppManager::class)));
		$attachment = $this->object(['getId' => fn () => 17, 'getFileName' => fn () => 'proof.pdf', 'getMimeType' => fn () => 'application/pdf']);
		$content = $this->object(['getSize' => fn () => 3, 'getContent' => fn () => 'one', 'getName' => fn () => 'proof.pdf', 'getType' => fn () => 'application/pdf']);
		$services->method('attachmentService')->willReturn($this->object(['getAttachment' => fn () => [$attachment, $content]]));
		$services->method('newOutgoingMessage')->willReturn($this->object(array_fill_keys(['setBodyPlain', 'setBodyHtml', 'setHtml', 'setRecipients', 'setAttachments'], fn () => null)));
		$services->method('transmission')->willReturn(new class($this->effects) {
			public function __construct(private array &$effects) {}
			public function saveLocalDraft(object $account, object $local): void { $this->effects[] = 'save'; }
		});
		$statusCalls = 0;
		$fetch = $this->object(['getSize' => fn () => 100, 'getStructure' => fn () => $this->object(['getParts' => fn () => []])]);
		$client = $this->object([
			'status' => function () use (&$statusCalls, $boundaryFails): array {
				if ($boundaryFails) { throw new \RuntimeException('IMAP unavailable'); }
				return ['uidnext' => ++$statusCalls === 1 ? 10 : 11, 'uidvalidity' => '1'];
			},
			'fetch' => fn () => $this->object(['first' => fn () => $fetch]), 'logout' => fn () => null,
		]);
		$services->method('clientFactory')->willReturn($this->object(['getClient' => fn () => $client]));
		$services->method('mailManager')->willReturn($this->object(['getImapMessage' => fn () => $this->object(['getAttachments' => fn () => [['id' => '2']]])]));
		$services->method('imapMessageMapper')->willReturn($this->object(['getAttachment' => fn () => $content]));
		return new MailAttachedDraftStore($services, $files, new MailDraftAttachmentReceipt($services));
	}
}
