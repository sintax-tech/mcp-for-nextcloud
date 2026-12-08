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
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Versions that silently omit attachments must refuse both planning and materialization without side effects. */
final class MailDraftFilesVersionTest extends TestCase {
	/** @return iterable<string,array{string,bool}> A supported runtime can be downgraded between operations. */
	public static function refusedVersions(): iterable {
		foreach (['5.0.0', '5.7.0', '5.9.0', '5.12.4', '', 'unknown', '6', '5.12'] as $version) {
			yield 'preview ' . $version => [$version, false];
			yield 'confirm ' . $version => [$version, true];
		}
		yield 'version lookup fails' => ['throws', true];
	}
	/** @return void Version refusal happens before all Files reads and native attachment copies. */
	#[DataProvider('refusedVersions')]
	public function testUnsupportedVersionsNeverInspectReadOrCopy(string $version, bool $confirm): void {
		$apps = $this->createMock(IAppManager::class);
		$lookup = $apps->expects(self::once())->method('getAppVersion')->with('mail');
		if ($version === 'throws') { $lookup->willThrowException(new \RuntimeException('No version')); }
		else { $lookup->willReturn($version); }
		$grants = $this->createMock(GrantPolicy::class); $grants->method('granted')->willReturn(true);
		$source = $this->createMock(AttachmentFiles::class);
		$source->expects(self::never())->method('inspect'); $source->expects(self::never())->method('contents');
		$copies = $this->createMock(MailAttachmentCopies::class); $copies->expects(self::never())->method('create');
		$work = new MailDraftFiles($grants, $source, $copies, new MailSaveBudget((new InMemoryConfig())->mock($this)), $apps);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('Mail 5.12.5 or later');
		if ($confirm) { $work->prepare('alice', [['path' => '/proof.pdf']]); }
		else { $work->preview('alice', ['/proof.pdf']); }
	}
	/** @return void A downgrade after a valid preview prevents the confirmed copy. */
	public function testVersionIsReadAgainBeforeMaterializing(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->expects(self::exactly(2))->method('getAppVersion')->with('mail')->willReturnOnConsecutiveCalls('5.12.5', '5.12.4');
		$row = ['path' => '/proof.pdf', 'size' => 3];
		$grants = $this->createStub(GrantPolicy::class); $grants->method('granted')->willReturn(true);
		$source = $this->createMock(AttachmentFiles::class); $source->expects(self::once())->method('inspect')->willReturn([$row]);
		$source->expects(self::never())->method('contents');
		$copies = $this->createMock(MailAttachmentCopies::class); $copies->expects(self::never())->method('create');
		$work = new MailDraftFiles($grants, $source, $copies, new MailSaveBudget((new InMemoryConfig())->mock($this)), $apps);
		self::assertSame([$row], $work->preview('alice', ['/proof.pdf']));
		$this->expectException(ToolFailure::class);
		$work->prepare('alice', [$row]);
	}
}
