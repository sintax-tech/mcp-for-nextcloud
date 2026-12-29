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

	/** @return void New results access explains the configured exclusion tag before touching Files. */
	public function testConfiguredExclusionHasASpecificRefusal(): void {
		$roots = $this->createMock(IRootFolder::class);
		$roots->expects(self::never())->method('getUserFolder');
		$visibility = $this->createStub(VisibilityGuard::class);
		$visibility->method('isConfigurationValid')->willReturn(true);
		$visibility->method('getHiddenTagIds')->willReturn([7]);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(ShareMessages::uploadExclusion());
		$this->uploads($roots, $this->createStub(IManager::class), $visibility)->inspect($this->state(new \stdClass()),
			['shareType' => IShare::TYPE_USER, 'shareWith' => 'bob'], true);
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
