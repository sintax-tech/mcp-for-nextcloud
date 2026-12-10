<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Creation;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\Creation\FileCreationFailure;
use OCA\Mcp\Modules\Files\Creation\FileExists;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Unit\Access\FileTypes\FileTypePolicyFixture;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use OCP\Files\InvalidPathException;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;
use Throwable;

final class ExclusiveFileCreationTest extends TestCase {
	public function testAcquiresAndReleasesLocksInViewOrderAndDispatchesEvents(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		$folder = $tree->node('/alice/files/docs');
		$creator = $tree->exclusiveCreation();

		$file = $creator->create(
			$folder,
			'report.txt',
			'hello world',
			$this->allowAllGuard(),
			FileTypePolicyFixture::off($this),
			static fn (Throwable $e): Throwable => $e,
			static fn (Throwable $e, ?File $f, ?int $id): FileCreationFailure => new FileCreationFailure('failed', $f?->getPath(), $id, $e),
		);

		$this->assertSame('/alice/files/docs/report.txt', $file->getPath());
		$this->assertSame('hello world', $tree->nodes['/alice/files/docs/report.txt']['content']);
		$this->assertSame([
			'acquire-s home::alice/files/docs/report.txt',
			'acquire-s home::alice/files/docs',
			'change-x home::alice/files/docs/report.txt',
			'change-s home::alice/files/docs/report.txt',
			'release-s home::alice/files/docs/report.txt',
			'release-s home::alice/files/docs',
		], $tree->locking->trace);
		$this->assertSame([], $tree->locking->locks);
		$this->assertSame([
			'create /docs/report.txt',
			'write /docs/report.txt',
			'post_create /docs/report.txt',
			'post_write /docs/report.txt',
		], $tree->hookSignals);
		$this->assertSame([], $tree->dispatchedEvents);
	}

	public function testStreamsMultiChunkResourceWithoutTruncating(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		$folder = $tree->node('/alice/files/docs');
		$payload = str_repeat('0123456789abcdef', 10000); // 160 KiB (> 2 chunks)
		$stream = fopen('php://temp', 'w+b');
		fwrite($stream, $payload);
		rewind($stream);

		try {
			$file = $tree->exclusiveCreation()->create(
				$folder,
				'big.bin',
				$stream,
				$this->allowAllGuard(),
				FileTypePolicyFixture::off($this),
				static fn (Throwable $e): Throwable => $e,
				static fn (Throwable $e, ?File $f, ?int $id): FileCreationFailure => new FileCreationFailure('failed', $f?->getPath(), $id, $e),
			);
		} finally {
			fclose($stream);
		}

		$this->assertSame(strlen($payload), $file->getSize());
		$this->assertSame($payload, $tree->nodes['/alice/files/docs/big.bin']['content']);
		$this->assertSame([], $tree->locking->locks);
	}

	public function testEmptyFileEmitsTheSameSignalsAsAnUpload(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');

		$file = $tree->exclusiveCreation()->create(
			$tree->node('/alice/files/docs'),
			'empty.txt',
			'',
			$this->allowAllGuard(),
			FileTypePolicyFixture::off($this),
			static fn (Throwable $e): Throwable => $e,
			static fn (Throwable $e, ?File $f, ?int $id): FileCreationFailure => new FileCreationFailure('failed', $f?->getPath(), $id, $e),
		);

		$this->assertSame(0, $file->getSize());
		$this->assertSame([
			'create /docs/empty.txt',
			'write /docs/empty.txt',
			'post_create /docs/empty.txt',
			'post_write /docs/empty.txt',
		], $tree->hookSignals);
	}

	public function testFolderOutsideUserFilesDispatchesTheTypedEventsInstead(): void {
		$tree = new FakeTree($this, '/__groupfolders/7');
		$tree->addFolder('/__groupfolders/7/docs');

		$this->create($tree, '/__groupfolders/7/docs', 'note.txt', 'x');

		$this->assertSame([], $tree->hookSignals);
		$this->assertCount(2, $tree->dispatchedEvents);
		$this->assertInstanceOf(NodeCreatedEvent::class, $tree->dispatchedEvents[0]);
		$this->assertInstanceOf(NodeWrittenEvent::class, $tree->dispatchedEvents[1]);
	}

	public function testPreHookVetoCreatesNothingAndReleasesEveryLock(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		$tree->hookVeto = static fn (string $signal): bool => $signal === 'write';

		try {
			$this->create($tree, '/alice/files/docs', 'vetoed.txt', 'data');
			$this->fail('Expected NotPermittedException');
		} catch (NotPermittedException) {
			$this->assertArrayNotHasKey('/alice/files/docs/vetoed.txt', $tree->nodes);
			$this->assertNotContains('change-x home::alice/files/docs/vetoed.txt', $tree->locking->trace);
			$this->assertSame([], $tree->locking->locks);
		}
	}

	public function testNativeWriterArrivingBetweenTheCheckAndTheWriteIsRefusedAndCreatesNothing(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		$key = $tree->lockKey('/alice/files/docs/race.txt');
		$peer = null;
		// A native writer (WebDAV PUT, View::touch()) takes the shared lock and must make it exclusive to create.
		$tree->hookVeto = function (string $signal) use ($tree, $key, &$peer): bool {
			if ($signal === 'create') {
				$peer = $this->nativeWriterCreatesEmptyFile($tree, $key, '/alice/files/docs/race.txt');
			}
			return false;
		};

		$file = $this->create($tree, '/alice/files/docs', 'race.txt', 'ours');

		$this->assertInstanceOf(LockedException::class, $peer);
		$this->assertSame('ours', $tree->nodes['/alice/files/docs/race.txt']['content']);
		$this->assertSame($tree->nodes['/alice/files/docs/race.txt']['id'], $file->getId());
		$this->assertSame([], $tree->locking->locks);
	}

	public function testNativeWriterArrivingDuringTheWriteIsRefused(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		$key = $tree->lockKey('/alice/files/docs/busy.txt');
		$peer = null;
		$tree->afterCreate = function () use ($tree, $key, &$peer): void {
			$peer = $this->nativeWriterCreatesEmptyFile($tree, $key, '/alice/files/docs/busy.txt');
		};

		$this->create($tree, '/alice/files/docs', 'busy.txt', 'ours');

		$this->assertInstanceOf(LockedException::class, $peer);
		$this->assertSame('ours', $tree->nodes['/alice/files/docs/busy.txt']['content']);
		$this->assertSame([], $tree->locking->locks);
	}

	public function testEmptyFileThatSlippedPastTheLockIsNeverAdoptedNorWritten(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		// A writer that ignores the locking (straight to the disk) creates the name after the first check.
		$tree->hookVeto = static function (string $signal) use ($tree): bool {
			if ($signal === 'write') {
				$tree->addFile('/alice/files/docs/slipped.txt', '', 'text/plain');
			}
			return false;
		};
		$writes = 0;
		$tree->beforeWrite = static function () use (&$writes): void {
			$writes++;
		};

		try {
			$this->create($tree, '/alice/files/docs', 'slipped.txt', 'ours');
			$this->fail('Expected FileExists');
		} catch (FileExists) {
			$this->assertSame('', $tree->nodes['/alice/files/docs/slipped.txt']['content']);
			$this->assertSame(0, $writes);
			$this->assertNotContains('post_create /docs/slipped.txt', $tree->hookSignals);
			$this->assertSame([], $tree->locking->locks);
		}
	}

	public function testOccupiedNameIsNeverWrittenOver(): void {
		$tree = new FakeTree($this);
		$tree->addFile('/alice/files/docs/taken.txt', 'theirs');
		$etag = $tree->nodes['/alice/files/docs/taken.txt']['etag'];

		try {
			$this->create($tree, '/alice/files/docs', 'taken.txt', 'ours');
			$this->fail('Expected FileExists');
		} catch (FileExists) {
			$this->assertSame('theirs', $tree->nodes['/alice/files/docs/taken.txt']['content']);
			$this->assertSame($etag, $tree->nodes['/alice/files/docs/taken.txt']['etag']);
			$this->assertSame([], $tree->hookSignals);
			$this->assertSame([], $tree->locking->locks);
		}
	}

	public function testFailsClosedWhenFileLockingConfigIsDisabled(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(false);

		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(CreationMessages::lockingUnavailable());

		$tree->exclusiveCreation($config)->create(
			$tree->node('/alice/files/docs'),
			'blocked.txt',
			'data',
			$this->allowAllGuard(),
			FileTypePolicyFixture::off($this),
			static fn (Throwable $e): Throwable => $e,
			static fn (Throwable $e, ?File $f, ?int $id): FileCreationFailure => new FileCreationFailure('failed', $f?->getPath(), $id, $e),
		);
	}

	public function testFailsClosedWhenStorageDoesNotSupportNativeLocking(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		$tree->supportsLocking = false;

		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(CreationMessages::lockingUnavailable());

		$tree->exclusiveCreation()->create(
			$tree->node('/alice/files/docs'),
			'blocked.txt',
			'data',
			$this->allowAllGuard(),
			FileTypePolicyFixture::off($this),
			static fn (Throwable $e): Throwable => $e,
			static fn (Throwable $e, ?File $f, ?int $id): FileCreationFailure => new FileCreationFailure('failed', $f?->getPath(), $id, $e),
		);
	}

	public function testRefusesWhenAnotherWriterHoldsTargetLockAndReleasesParentLock(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		$targetKey = $tree->lockKey('/alice/files/docs/raced.txt');
		$tree->locking->acquireLock($targetKey, ILockingProvider::LOCK_SHARED, '/alice/files/docs/raced.txt');

		try {
			$tree->exclusiveCreation()->create(
				$tree->node('/alice/files/docs'),
				'raced.txt',
				'data',
				$this->allowAllGuard(),
				FileTypePolicyFixture::off($this),
				static fn (Throwable $e): Throwable => $e,
				static fn (Throwable $e, ?File $f, ?int $id): FileCreationFailure => new FileCreationFailure('failed', $f?->getPath(), $id, $e),
			);
			$this->fail('Expected LockedException');
		} catch (LockedException) {
			$this->assertArrayNotHasKey('/alice/files/docs/raced.txt', $tree->nodes);
			// Only the peer's original shared lock remains; parent and caller locks are released.
			$this->assertSame([$targetKey => 1], $tree->locking->locks);
		}
	}

	public function testRefusesConcurrentEmptyFileCreatedBeforeExclusiveLock(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		$tree->beforeCreate = static function (string $abs) use ($tree): void {
			$tree->addFile($abs, '', 'application/octet-stream');
		};

		try {
			$tree->exclusiveCreation()->create(
				$tree->node('/alice/files/docs'),
				'raced.bin',
				'real-bytes',
				$this->allowAllGuard(),
				FileTypePolicyFixture::off($this),
				static fn (Throwable $e): Throwable => $e,
				static fn (Throwable $e, ?File $f, ?int $id): FileCreationFailure => new FileCreationFailure('failed', $f?->getPath(), $id, $e),
			);
			$this->fail('Expected FileExists');
		} catch (FileExists) {
			$this->assertSame('', $tree->nodes['/alice/files/docs/raced.bin']['content']);
			$this->assertSame([], $tree->locking->locks);
		}
	}

	public function testHidesCollisionWithInaccessibleExistingNodeUnderLock(): void {
		$tree = new FakeTree($this);
		$tree->addFile('/alice/files/docs/secret.txt', 'secret');
		$guard = $this->createMock(FilesAccessGuard::class);
		$guard->method('assertVisible')->willThrowException(new ToolFailure(CommonMessages::notFound()));

		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(CommonMessages::notFound());

		try {
			$tree->exclusiveCreation()->create(
				$tree->node('/alice/files/docs'),
				'secret.txt',
				'attempt',
				$guard,
				FileTypePolicyFixture::off($this),
				static fn (Throwable $e): Throwable => $e,
				static fn (Throwable $e, ?File $f, ?int $id): FileCreationFailure => new FileCreationFailure('failed', $f?->getPath(), $id, $e),
			);
		} finally {
			$this->assertSame('secret', $tree->nodes['/alice/files/docs/secret.txt']['content']);
			$this->assertSame([], $tree->locking->locks);
		}
	}

	public function testRefusesBeforeOpeningWhenQuotaCannotFitExpectedSize(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		$tree->freeSpace = 5;

		$this->expectException(NotEnoughSpaceException::class);

		try {
			$tree->exclusiveCreation()->create(
				$tree->node('/alice/files/docs'),
				'too-big.txt',
				'123456',
				$this->allowAllGuard(),
				FileTypePolicyFixture::off($this),
				static fn (Throwable $e): Throwable => $e,
				static fn (Throwable $e, ?File $f, ?int $id): FileCreationFailure => new FileCreationFailure('failed', $f?->getPath(), $id, $e),
			);
		} finally {
			$this->assertArrayNotHasKey('/alice/files/docs/too-big.txt', $tree->nodes);
			$this->assertSame([], $tree->locking->locks);
		}
	}

	public function testMidWriteQuotaTruncationLeavesFileBehindAndReportsFailure(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		$tree->freeSpace = 10;
		$tree->shortWrite = true;
		$tree->afterCreate = static function () use ($tree): void {
			$tree->freeSpace = 2;
		};

		try {
			$tree->exclusiveCreation()->create(
				$tree->node('/alice/files/docs'),
				'partial.bin',
				'123456',
				$this->allowAllGuard(),
				FileTypePolicyFixture::off($this),
				static fn (Throwable $e): Throwable => $e,
				static fn (Throwable $e, ?File $f, ?int $id): FileCreationFailure => new FileCreationFailure('left-behind', $f?->getPath(), $id, $e),
			);
			$this->fail('Expected FileCreationFailure');
		} catch (FileCreationFailure $failure) {
			$this->assertInstanceOf(NotEnoughSpaceException::class, $failure->getPrevious());
			$this->assertSame('/alice/files/docs/partial.bin', $failure->path);
			$this->assertNotNull($failure->fileId);
			$this->assertArrayHasKey('/alice/files/docs/partial.bin', $tree->nodes);
			$this->assertSame([], $tree->locking->locks);
		}
	}

	public function testVerifyPathFailureThrowsOpaqueValidationErrorBeforeLocking(): void {
		$tree = new FakeTree($this);
		$tree->addFolder('/alice/files/docs');
		$tree->verifyPath = static function (): void {
			throw new InvalidPathException('internal invalid path detail');
		};

		try {
			$tree->exclusiveCreation()->create(
				$tree->node('/alice/files/docs'),
				'bad.txt',
				'x',
				$this->allowAllGuard(),
				FileTypePolicyFixture::off($this),
				static fn (Throwable $e): Throwable => $e,
				static fn (Throwable $e, ?File $f, ?int $id): FileCreationFailure => new FileCreationFailure('failed', $f?->getPath(), $id, $e),
			);
			$this->fail('Expected ArgumentValidationException');
		} catch (ArgumentValidationException $e) {
			$this->assertSame('path', $e->details()['field']);
			$this->assertSame(CreationMessages::newFileNameRule(), $e->details()['rule']);
			$this->assertSame([], $tree->locking->trace);
		}
	}

	/**
	 * What a native writer does to create an empty file: shared lock, then exclusive to write, released either way.
	 *
	 * @return LockedException|null the refusal it met, null when it created the file
	 */
	private function nativeWriterCreatesEmptyFile(FakeTree $tree, string $key, string $path): ?LockedException {
		try {
			$tree->locking->acquireLock($key, ILockingProvider::LOCK_SHARED, $path);
		} catch (LockedException $e) {
			return $e;
		}
		try {
			$tree->locking->changeLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		} catch (LockedException $e) {
			$tree->locking->releaseLock($key, ILockingProvider::LOCK_SHARED);
			return $e;
		}
		$tree->addFile($path, '', 'text/plain');
		$tree->locking->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
		return null;
	}

	/** Creates a file through the tree's exclusive creator with every gate open. */
	private function create(FakeTree $tree, string $folder, string $name, string $content): File {
		return $tree->exclusiveCreation()->create(
			$tree->node($folder),
			$name,
			$content,
			$this->allowAllGuard(),
			FileTypePolicyFixture::off($this),
			static fn (Throwable $e): Throwable => $e,
			static fn (Throwable $e, ?File $f, ?int $id): FileCreationFailure => new FileCreationFailure('failed', $f?->getPath(), $id, $e),
		);
	}

	private function allowAllGuard(): FilesAccessGuard {
		return $this->createMock(FilesAccessGuard::class);
	}
}
