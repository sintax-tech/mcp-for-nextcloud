<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Creation;

use OCA\Mcp\Modules\Files\Deletion\Sharing\{DeleteLocalOrigin, DeleteShareAdmission};
use OCA\Mcp\Modules\Files\Integration\PrivateFileCreation;
use OCA\Mcp\Platform\Backups\{BackupLocation, BackupSettingsDocument};
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCP\Files\{Folder, IHomeStorage, IRootFolder};
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\{ILockingStorage, ISharedStorage};
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Share\IManager;
use PHPUnit\Framework\TestCase;

/** Isolates the native Files admission and the lock held by the waiver. */
final class PrivateFileCreationTest extends TestCase {
	/** @var string test-owned local home */
	private string $home;

	/** @return void */
	protected function setUp(): void {
		$this->home = realpath(sys_get_temp_dir()) . '/mcp-cp86-' . bin2hex(random_bytes(8));
		mkdir($this->home . '/Private/Inside', 0700, true);
	}

	/** @return void */
	protected function tearDown(): void {
		if (is_link($this->home . '/Alias')) {
			unlink($this->home . '/Alias');
		}
		rmdir($this->home . '/Private/Inside');
		rmdir($this->home . '/Private');
		rmdir($this->home);
	}

	/** @return void an unlock exception after the write preserves its receipt */
	public function testUnlockFailureCannotMaskReceipt(): void {
		$service = $this->boundary('Private/Inside', unlockFails: true);
		self::assertSame(['created' => true], $service->run('alice', '/Private/Inside/new.md', static fn (): array => ['created' => true]));
	}

	/** @return void admission checks every physical ancestor, even when native metadata looks personal */
	public function testRefusesASymlinkInAnAncestor(): void {
		self::assertTrue(symlink($this->home . '/Private', $this->home . '/Alias'));
		$service = $this->boundary('Alias/Inside');
		self::assertNull($service->run('alice', '/Alias/Inside/new.md', static fn () => self::fail('Symlink admitted')));
	}

	/** @return void a received share cannot be mistaken for a local private folder */
	public function testRefusesReceivedShare(): void {
		$service = $this->boundary('Private/Inside', received: true);
		self::assertNull($service->run('alice', '/Private/Inside/new.md', static fn () => self::fail('Received share admitted')));
	}

	/**
	 * @param string $relative actor path to the parent
	 * @param bool $received model a received share on separate storage
	 * @param bool $unlockFails simulate a native lock cleanup error
	 */
	private function boundary(string $relative, bool $received = false, bool $unlockFails = false): PrivateFileCreation {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$local = $this->createMockForIntersectionOfInterfaces([IHomeStorage::class, ILockingStorage::class]);
		$local->method('instanceOfStorage')->willReturnCallback(static fn (string $type): bool => $type !== ISharedStorage::class);
		$local->method('getId')->willReturn('home::alice');
		$local->method('getLocalFile')->willReturnCallback(fn (string $path): string => $this->home . ($path === '' ? '' : '/' . $path));
		$mount = $this->createStub(IMountPoint::class);
		$mount->method('getMountPoint')->willReturn('/alice');
		$root = $this->createStub(Folder::class);
		$root->method('getPath')->willReturn('/alice/files');
		$root->method('getId')->willReturn(1);
		$root->method('getStorage')->willReturn($local);
		$root->method('getInternalPath')->willReturn('');
		$root->method('getOwner')->willReturn($user);
		$root->method('getMountPoint')->willReturn($mount);
		$parent = $this->createMock(Folder::class);
		$parent->method('getPath')->willReturn('/alice/files/' . $relative);
		$parent->method('getId')->willReturn(2);
		$parent->method('getInternalPath')->willReturn($relative);
		$parent->method('getParent')->willReturn($root);
		$parent->method('getOwner')->willReturn($user);
		$parent->method('getMountPoint')->willReturn($mount);
		$storage = $local;
		if ($received) {
			$storage = $this->createMockForIntersectionOfInterfaces([ISharedStorage::class, ILockingStorage::class]);
			$storage->method('instanceOfStorage')->willReturnCallback(static fn (string $type): bool => $type !== IHomeStorage::class);
			$storage->expects(self::never())->method('getLocalFile');
		}
		$parent->method('getStorage')->willReturn($storage);
		$parent->expects(self::once())->method('lock')->with(ILockingProvider::LOCK_SHARED);
		$unlock = $parent->expects(self::once())->method('unlock')->with(ILockingProvider::LOCK_SHARED);
		if ($unlockFails) {
			$unlock->willThrowException(new \RuntimeException('unlock failed'));
		}
		$root->method('get')->with($relative)->willReturn($parent);
		$roots = $this->createStub(IRootFolder::class);
		$roots->method('getUserFolder')->willReturn($root);
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(true);
		$sharing = $this->createStub(IManager::class);
		$sharing->method('getAccessList')->willReturn(['users' => ['alice'], 'remote' => false, 'public' => false, 'mail' => []]);
		$document = $this->createMock(BackupSettingsDocument::class);
		$document->expects(self::never())->method('read');
		$location = new BackupLocation($document);
		return new PrivateFileCreation(new ActorRoot($roots, $session), new DeleteShareAdmission(new DeleteLocalOrigin($location), $sharing),
			$config, $this->createStub(ILockingProvider::class));
	}
}
