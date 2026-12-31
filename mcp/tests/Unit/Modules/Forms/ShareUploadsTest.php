<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

use OCA\Mcp\Access\ResourceScope\EffectiveProtection;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Integration\ShareUploads;
use OCA\Mcp\Modules\Forms\Presentation\ShareMessages;
use OCP\Files\{Folder, IRootFolder};
use OCP\Share\{IManager, IShare};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A restrictive destination prevents new exposure and does not interfere with revocation. */
final class ShareUploadsTest extends TestCase {
	/** @return iterable<string,array{bool,bool}> Each native folder kind the old ownership check blocked. */
	public static function existingFolders(): iterable {
		yield 'group folder' => [false, false];
		yield 'external storage' => [true, false];
		yield 'received share' => [false, true];
	}

	/** @return void Withdrawal reads only folders native Forms selects and their precise recipient shares. */
	#[DataProvider('existingFolders')]
	public function testRevocationDoesNotResolveOrValidateTheGrantDestination(bool $mounted, bool $shared): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(21);
		$folder->expects(self::never())->method('getOwner');
		$folder->method('isMounted')->willReturn($mounted);
		$folder->method('isShared')->willReturn($shared);
		$shares = $this->createMock(IManager::class);
		$shares->expects(self::once())->method('getSharesBy')->with('alice', IShare::TYPE_USER, $folder, false, -1)->willReturn([]);
		$roots = $this->createMock(IRootFolder::class);
		$roots->expects(self::never())->method('getUserFolder');
		$visibility = $this->createMock(VisibilityGuard::class);
		$visibility->expects(self::never())->method('getHiddenTagIds');
		$paths = new class($folder) {
			public function __construct(private Folder $folder) {}
			public function getAllFormFoldersById(int $id, string $actor): array { return [$this->folder]; }
		};
		$result = $this->uploads($roots, $shares, $visibility)->inspect($this->state($paths),
			['shareType' => IShare::TYPE_USER, 'shareWith' => 'bob'], false);
		self::assertSame(['parent' => null, 'target' => null, 'matches' => [21 => []]], $result);
	}

	/** @return iterable<string,array{int,int,bool}> Only exact current folder read shares can bypass the gate. */
	public static function existingShareEvidence(): iterable {
		yield 'shared current destination' => [21, \OCP\Constants::PERMISSION_READ, true];
		yield 'share only on an old folder' => [22, \OCP\Constants::PERMISSION_READ, false];
		yield 'share without read on current folder' => [21, 0, false];
	}

	/** @return void Configured exclusions block new folder exposure even when results is already granted. */
	#[DataProvider('existingShareEvidence')]
	public function testOnlyCurrentReadableDirectShareAvoidsGrantChecks(int $sharedFolderId, int $permissions, bool $currentShare): void {
		$target = $this->createStub(Folder::class);
		$target->method('getId')->willReturn(21);
		$other = $this->createStub(Folder::class);
		$other->method('getId')->willReturn(22);
		$root = $this->createStub(Folder::class);
		$root->method('get')->with('Forms/1 - Proof')->willReturn($target);
		$roots = $this->createStub(IRootFolder::class);
		$roots->method('getUserFolder')->willReturn($root);
		$share = $this->createStub(IShare::class);
		$share->method('getSharedWith')->willReturn('bob');
		$share->method('getPermissions')->willReturn($permissions);
		$share->method('getId')->willReturn('36');
		$shares = $this->createStub(IManager::class);
		$shares->method('getSharesBy')->willReturnCallback(
			static fn (string $uid, int $type, Folder $folder): array => $folder->getId() === $sharedFolderId ? [$share] : []);
		$visibility = $this->createMock(VisibilityGuard::class);
		$visibility->expects($currentShare ? self::never() : self::once())->method('isConfigurationValid')->willReturn(true);
		$visibility->method('getHiddenTagIds')->willReturn([7]);
		$paths = new class([$target, $other]) {
			public function __construct(private array $folders) {}
			public function getAllFormFoldersById(int $id, string $actor): array { return $this->folders; }
			public function getFormUploadedFilesFolderPath(object $form): string { return 'Forms/1 - Proof'; }
		};
		if (!$currentShare) {
			$this->expectException(ToolFailure::class);
			$this->expectExceptionMessage(ShareMessages::uploadExclusion());
		}
		$evidence = $this->uploads($roots, $shares, $visibility)->inspect($this->state($paths),
			['shareType' => IShare::TYPE_USER, 'shareWith' => 'bob'], true);
		self::assertSame(21, $evidence['target']);
		self::assertSame(['36'], $evidence['matches'][21]);
	}

	private function state(object $paths): array {
		return ['form' => new class {
			public function getOwnerId(): string { return 'alice'; }
			public function getId(): int { return 1; }
		}, 'get' => static fn () => $paths];
	}

	private function uploads(IRootFolder $roots, IManager $shares, VisibilityGuard $visibility): ShareUploads {
		$protection = (new \ReflectionClass(EffectiveProtection::class))->newInstanceWithoutConstructor();
		return new ShareUploads($roots, $shares, $visibility, $protection);
	}
}
