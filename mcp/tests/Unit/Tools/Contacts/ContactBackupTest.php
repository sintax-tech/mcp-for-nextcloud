<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Contacts;

use DateTimeImmutable;
use OCA\Mcp\Modules\Contacts\Backup\ContactBackup;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

/** Verifies full vCard backups, collision handling and failure before contact deletion. */
final class ContactBackupTest extends TestCase {
	private const CARD = "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Name\r\nUID:c1\r\nX-SECRET:retain\r\nEND:VCARD\r\n";
	private ContactBackup $backup;
	private bool $collision = false;
	private bool $lateCollision = false;
	private int $attempt = 0;
	private Folder $folder;
	private File $copy;
	private ILockingProvider $locks;

	protected function setUp(): void {
		$tree = new \OCA\Mcp\Tests\Unit\Tools\FakeTree($this);
		$roots = $this->createMock(IRootFolder::class);
		$root = $this->createMock(Folder::class);
		$this->folder = $this->createMock(Folder::class);
		$this->copy = $this->createMock(File::class);
		$roots->method('getUserFolder')->with('alice')->willReturn($root);
		$root->method('nodeExists')->willReturn(true);
		$root->method('get')->willReturn($this->folder);
		$this->folder->method('nodeExists')->willReturnCallback(
			function ($name) {
				if (!str_ends_with($name, '.vcf')) {
					return true;
				}
				return $this->lateCollision || ($this->collision && ++$this->attempt === 1);
			}
		);
		$this->folder->method('get')->willReturn($this->folder);
		$path = '/alice/files/MCP backups/Contacts/Team';
		$tree->addFolder($path);
		$this->folder->method('getPath')->willReturn($path);
		$this->folder->method('getInternalPath')->willReturn(ltrim($path, '/'));
		$this->folder->method('getStorage')->willReturn($tree->node($path)->getStorage());
		$this->copy->method('getPath')->willReturn('/alice/files/MCP backups/Contacts/Team/copy.vcf');
		$root->method('getRelativePath')->willReturn('MCP backups/Contacts/Team/copy.vcf');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('now')->willReturn(new DateTimeImmutable('2026-10-01T12:00:00Z'));
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('America/Sao_Paulo');
		$this->locks = $this->createMock(ILockingProvider::class);
		$this->backup = new ContactBackup($roots, $time, $config, $this->locks);
	}

	/** Emits the native pre-write signal before the test contact backup is returned. */
	private function nativeCreate(string $name): File {
		$run = true;
		\OC_Hook::emit('OC_Filesystem', 'write', ['path' => '/MCP backups/Contacts/Team/' . $name, 'run' => &$run]);
		if (!$run) {
			throw new \OCP\Files\NotPermittedException();
		}
		return $this->copy;
	}

	public function testFullVcardIsReadBackAndUniqueNameUsesAccountTimezone(): void {
		$this->copy->method('getContent')->willReturn(self::CARD);
		$this->folder->expects(self::once())->method('newFile')->with(
			self::matchesRegularExpression('/^Name\.20261001-090000-[a-f0-9]{16}\.vcf$/'),
			self::CARD
		)->willReturnCallback($this->nativeCreate(...));
		$this->locks->expects(self::once())->method('acquireLock')->with(
			self::stringStartsWith('mcp-contact-backup/'),
			ILockingProvider::LOCK_EXCLUSIVE
		);
		$this->locks->expects(self::once())->method('releaseLock');
		self::assertSame(
			'/MCP backups/Contacts/Team/copy.vcf',
			$this->backup->save('alice', 'Team', 'Name', self::CARD)
		);
	}

	public function testVerificationFailureFailsClosedAndReleasesMutex(): void {
		$this->copy->method('getContent')->willReturn('truncated');
		$this->folder->method('newFile')->willReturnCallback($this->nativeCreate(...));
		$this->locks->expects(self::once())->method('releaseLock');
		$this->expectException(\OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure::class);
		$this->expectExceptionMessage('The contact backup could not be saved and verified; the contact was not deleted.');
		$this->backup->save('alice', 'Team', 'Name', self::CARD);
	}

	/** A backup folder locked by files_lock is a lock refusal, not a generic failure; the contact stays. */
	public function testALockedBackupFolderIsALockRefusal(): void {
		$this->folder->method('newFile')->willThrowException(new \OCP\Lock\ManuallyLockedException('/alice/files/MCP backups/Contacts/Team/x.vcf', null, 'files_lock/x', 'pedro', -1));
		$this->locks->expects(self::once())->method('releaseLock');
		try {
			$this->backup->save('alice', 'Team', 'Name', self::CARD);
			self::fail('a locked backup folder was accepted');
		} catch (\OCA\Mcp\Platform\FileAccess\LockWriteFailure $e) {
			self::assertStringStartsWith(\OCA\Mcp\Platform\FileAccess\LockMessages::lockedWithoutDetails(), $e->getMessage());
			self::assertStringEndsWith('The contact backup could not be saved and verified; the contact was not deleted.', $e->getMessage());
		}
	}

	public function testUnsafeNamesCannotEscapeBackupDirectory(): void {
		self::assertSame(
			'/MCP backups/Contacts/_.._etc_passwd',
			$this->backup->directory('/../etc/passwd')
		);
		self::assertSame('/MCP backups/Contacts/contact', $this->backup->directory('..'));
	}

	/** A peer occupying the chosen vCard name before the View hook prevents deletion of the contact. */
	public function testLateCollisionVetoesBackup(): void {
		$this->copy->expects(self::never())->method('getContent');
		$this->folder->method('newFile')->willReturnCallback(function (string $name): File {
			$this->lateCollision = true;
			return $this->nativeCreate($name);
		});
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('The contact backup could not be saved and verified; the contact was not deleted.');
		$this->backup->save('alice', 'Team', 'Name', self::CARD);
	}

	public function testCollisionUsesAnotherNameAndNeverOverwrites(): void {
		$this->copy->method('getContent')->willReturn(self::CARD);
		$this->collision = true;
		$this->folder->expects(self::once())
			->method('newFile')
			->with(self::matchesRegularExpression('/-2\.vcf$/'), self::CARD)
			->willReturnCallback($this->nativeCreate(...));
		$this->backup->save('alice', 'Team', 'Name', self::CARD);
	}
}
