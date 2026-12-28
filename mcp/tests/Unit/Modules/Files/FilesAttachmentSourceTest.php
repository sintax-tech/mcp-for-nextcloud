<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Discovery\{CapabilityRegistry, ToolAccess};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Reading\FilesAttachmentSource;
use OCA\Mcp\Platform\FileAccess\{ActorRoot, CommonMessages};
use OCP\Files\{File, Folder, IRootFolder, Node, NotFoundException};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Attachment binary reads must keep Files authorization and snapshot boundaries. */
final class FilesAttachmentSourceTest extends TestCase {
	/** @return void Scope/alias exclusions and folders have the same safe refusal as missing nodes. */
	public function testHiddenFolderAndMissingHaveTheSameRefusal(): void {
		foreach (['hidden', 'folder', 'missing'] as $case) {
			$node = $this->createMock($case === 'folder' ? Folder::class : File::class);
			$node->method('isReadable')->willReturn(true);
			$guard = $this->createMock(FilesAccessGuard::class);
			if ($case === 'hidden') { $guard->method('assertVisible')->willThrowException(new ToolFailure('Private alias')); }
			$source = $this->source($node, $guard, $case === 'missing');
			try { $source->inspect('alice', ['/proof.pdf']); self::fail('Unavailable attachment was admitted'); }
			catch (ToolFailure $failure) { self::assertSame(CommonMessages::notFound(), $failure->getMessage()); }
		}
	}
	/** @return void A changed ETag is refused before any file bytes are read. */
	public function testChangedEtagPreventsBinaryRead(): void {
		$file = $this->file();
		$file->method('getEtag')->willReturnOnConsecutiveCalls('v1', 'v2');
		$file->expects(self::never())->method('fopen');
		$source = $this->source($file, $this->createMock(FilesAccessGuard::class));
		$plan = $source->inspect('alice', ['/proof.pdf']);
		$this->expectException(ToolFailure::class);
		$source->contents('alice', $plan, 3);
	}
	/** @return void Successful reads preserve exact bytes and revalidate the complete metadata set afterward. */
	public function testExactBinaryReadRevalidatesMetadata(): void {
		$file = $this->file(); $file->method('getEtag')->willReturn('v1');
		$file->expects(self::once())->method('fopen')->with('r')->willReturnCallback(static function () {
			$stream = fopen('php://temp', 'w+b'); fwrite($stream, 'one'); rewind($stream); return $stream;
		});
		$guard = $this->createMock(FilesAccessGuard::class);
		$guard->expects(self::atLeast(3))->method('assertVisible')->with($file);
		$source = $this->source($file, $guard);
		$plan = $source->inspect('alice', ['/proof.pdf']);
		self::assertSame(['one'], $source->contents('alice', $plan, 3));
	}

	/** @return void A file larger than the captured total budget is refused before reading it. */
	public function testAggregateBudgetPreventsRead(): void {
		$file = $this->file(); $file->method('getEtag')->willReturn('v1');
		$file->expects(self::never())->method('fopen');
		$source = $this->source($file, $this->createMock(FilesAccessGuard::class));
		$plan = $source->inspect('alice', ['/proof.pdf']);
		$this->expectException(ToolFailure::class);
		$source->contents('alice', $plan, 2);
	}
	/** @return void Guests or a denied Files grant cannot inspect the node. */
	public function testFilesAdmissionRunsBeforeNodeLookup(): void {
		foreach ([[false, true], [true, false]] as [$grant, $guest]) {
			$file = $this->file();
			$file->expects(self::never())->method('getSize');
			$source = $this->source($file, $this->createMock(FilesAccessGuard::class), false, $grant, $guest);
			try { $source->inspect('alice', ['/proof.pdf']); self::fail('Files admission was bypassed'); }
			catch (ToolFailure $failure) { self::assertSame(CommonMessages::notFound(), $failure->getMessage()); }
		}
	}
	/** @return \PHPUnit\Framework\MockObject\MockObject&File Regular readable PDF metadata. */
	private function file(?\OCP\Files\Storage\IStorage $storage = null): File {
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage ?? $this->createStub(\OCP\Files\Storage\IStorage::class));
		$file->method('isReadable')->willReturn(true); $file->method('getSize')->willReturn(3);
		$file->method('getId')->willReturn(42); $file->method('getName')->willReturn('proof.pdf');
		$file->method('getMimetype')->willReturn('application/pdf');
		return $file;
	}
	/**
	 * @param Node $node Native file/folder.
	 * @param FilesAccessGuard $guard Alias/scope/exclusion gate.
	 * @param bool $missing Native lookup failure.
	 * @param bool $grant Effective Files read grant.
	 * @param bool $guestAllowed Guests permits Files.
	 * @return FilesAttachmentSource Protected source with a real ToolAccess and ActorRoot.
	 */
	private function source(Node $node, FilesAccessGuard $guard, bool $missing = false, bool $grant = true, bool $guestAllowed = true): FilesAttachmentSource {
		$policy = $this->createMock(GrantPolicy::class); $policy->method('grantedAny')->willReturn($grant);
		$guests = $this->createMock(GuestRestrictions::class); $guests->method('allowsApp')->willReturn($guestAllowed);
		$access = new ToolAccess($policy, $this->createStub(\OCP\App\IAppManager::class), $this->createStub(\OCP\IUserManager::class), $guests, new CapabilityRegistry([], new NullLogger()));
		$root = $this->createMock(Folder::class); $root->method('getPath')->willReturn('/alice/files');
		if ($missing) { $root->method('get')->willThrowException(new NotFoundException()); } else { $root->method('get')->willReturn($node); }
		$roots = $this->createMock(IRootFolder::class); $roots->method('getUserFolder')->with('alice')->willReturn($root);
		$user = $this->createStub(\OCP\IUser::class); $user->method('getUID')->willReturn('alice');
		$session = $this->createStub(\OCP\IUserSession::class); $session->method('getUser')->willReturn($user);
		return new FilesAttachmentSource($access, new ActorRoot($roots, $session), $guard);
	}

	/** Collectives and Mail copies both revalidate the source before opening any attachment bytes. */
	public function testRevokedDownloadPermissionPreventsAttachmentCopy(): void {
		$download = true;
		$attributes = $this->createMock(\OCP\Share\IAttributes::class);
		$attributes->method('getAttribute')->with('permissions', 'download')->willReturnCallback(static function () use (&$download): bool { return $download; });
		$sourceShare = $this->createMock(\OCP\Share\IShare::class);
		$sourceShare->method('getAttributes')->willReturn($attributes);
		$storage = $this->createMock(\OCP\Files\Storage\ISharedStorage::class);
		$storage->method('instanceOfStorage')->with(\OCP\Files\Storage\ISharedStorage::class)->willReturn(true);
		$storage->method('getShare')->willReturn($sourceShare);
		$file = $this->file($storage);
		$file->method('getEtag')->willReturn('v1');
		$file->expects(self::never())->method('fopen');
		$source = $this->source($file, $this->createMock(FilesAccessGuard::class));
		$plan = $source->inspect('alice', ['/proof.pdf']);

		$download = false;
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(CommonMessages::notFound());
		$source->contents('alice', $plan, 3);
	}

}
