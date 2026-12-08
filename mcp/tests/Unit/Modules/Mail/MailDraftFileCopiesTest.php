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
use OCA\Mcp\Modules\Mail\MailAttachmentCopies;
use OCA\Mcp\Modules\Mail\Writing\MailSaveBudget;
use OCA\Mcp\Platform\FileAccess\AttachmentFiles;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use PHPUnit\Framework\TestCase;

/** All bytes and native copies are verified before a draft can be saved. */
final class MailDraftFileCopiesTest extends TestCase {
	/** @return array<string,mixed> One planned file. */
	private function file(string $name): array {
		return ['path' => '/' . $name, 'name' => $name, 'fileId' => 42, 'etag' => 'v1', 'size' => 3, 'mime' => 'application/pdf'];
	}
	/** @return void A second copy failure removes only the first copy made by this attempt. */
	public function testFailedCopyCleansUpTheAttempt(): void {
		$source = $this->createMock(AttachmentFiles::class);
		$rows = [$this->file('a.pdf'), $this->file('b.pdf')];
		$source->expects(self::once())->method('contents')->with('alice', $rows, self::anything())->willReturn(['one', 'two']);
		$copies = $this->createMock(MailAttachmentCopies::class);
		$count = 0;
		$copies->expects(self::exactly(2))->method('create')->willReturnCallback(static function () use (&$count): int {
			if (++$count === 2) { throw new \RuntimeException('Storage failure'); }
			return 17;
		});
		$copies->expects(self::once())->method('remove')->with('alice', 17);
		$this->expectException(ToolFailure::class);
		$this->work($source, $copies)->prepare('alice', $rows);
	}
	/** @return void A missing or altered copy is refused, and every owned id is cleaned up. */
	public function testCopyMismatchPreventsDraftCreation(): void {
		$source = $this->createMock(AttachmentFiles::class);
		$source->method('contents')->willReturn(['one']);
		$copies = $this->createMock(MailAttachmentCopies::class);
		$copies->method('create')->willReturn(17);
		$copies->expects(self::once())->method('verify')->with('alice', 17, $this->file('a.pdf'), 'one')->willReturn(false);
		$copies->expects(self::once())->method('remove')->with('alice', 17);
		$this->expectException(ToolFailure::class);
		$this->work($source, $copies)->prepare('alice', [$this->file('a.pdf')]);
	}
	/** @return void Every copy must pass verification before returning the complete native id list. */
	public function testAllCopiesAreVerifiedBeforeTheyCanBeUsed(): void {
		$source = $this->createMock(AttachmentFiles::class);
		$source->method('contents')->willReturn(['one']);
		$copies = $this->createMock(MailAttachmentCopies::class);
		$copies->method('create')->willReturn(17);
		$copies->expects(self::once())->method('verify')->willReturn(true);
		$copies->expects(self::never())->method('remove');
		self::assertSame([$this->file('a.pdf') + ['localId' => 17, 'sha256' => hash('sha256', 'one')]], $this->work($source, $copies)->prepare('alice', [$this->file('a.pdf')]));
	}
	/** @return void Without the new grant no path is inspected or read. */
	public function testDeniedAttachmentGrantNeverReadsFiles(): void {
		$source = $this->createMock(AttachmentFiles::class);
		$source->expects(self::never())->method('inspect');
		$copies = $this->createMock(MailAttachmentCopies::class);
		$this->expectException(ToolFailure::class);
		$this->work($source, $copies, false)->preview('alice', ['/a.pdf']);
	}
	/**
	 * @param AttachmentFiles $source Protected Files port.
	 * @param MailAttachmentCopies $copies Native copy port.
	 * @param bool $allowed Attachment permission.
	 * @return MailDraftFiles The work under test.
	 */
	private function work(AttachmentFiles $source, MailAttachmentCopies $copies, bool $allowed = true): MailDraftFiles {
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('granted')->willReturn($allowed);
		$apps = $this->createStub(\OCP\App\IAppManager::class); $apps->method('getAppVersion')->willReturn('5.12.5');
		return new MailDraftFiles($grants, $source, $copies, new MailSaveBudget((new InMemoryConfig())->mock($this)), $apps);
	}
}
