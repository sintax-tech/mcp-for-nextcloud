<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Modules\Files\Integration\ExclusiveMoveWrapper;
use OCA\Mcp\Modules\Files\Reorganization\FolderMoveRefused;
use OCA\Mcp\Tests\Unit\Tools\FakeLockingStorage;
use OCA\Mcp\Tests\Unit\Tools\InMemoryLockingProvider;
use OCP\Files\Storage\ILockingStorage;
use OCP\Files\Storage\IStorage;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The check belongs to one native call: that source storage, that pair of paths, with both locks promoted. */
final class ExclusiveMoveWrapperTest extends TestCase {
	private InMemoryLockingProvider $locks;
	private int $checks = 0;
	/** @var list<string> native calls that reached the storage */
	private array $calls = [];

	protected function setUp(): void {
		$this->locks = new InMemoryLockingProvider();
	}

	/** @param IStorage|null $source storage of the source mount @return ExclusiveMoveWrapper wrapper with the target locked */
	private function wrapper(?IStorage $source): ExclusiveMoveWrapper {
		$this->locks->acquireLock('target', ILockingProvider::LOCK_EXCLUSIVE);
		return new ExclusiveMoveWrapper($this->storage(), $source, 'from', 'target', static fn (): bool => true, function (): void {
			$this->checks++;
		});
	}

	private function storage(): FakeLockingStorage {
		$storage = $this->createMock(FakeLockingStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(static fn (string $class): bool => $class === ILockingStorage::class);
		foreach (['acquireLock', 'changeLock', 'releaseLock'] as $call) {
			$storage->method($call)->willReturnCallback(static fn (string $path, int $type, ILockingProvider $provider) => $provider->$call($path, $type));
		}
		foreach (['rename', 'moveFromStorage'] as $call) {
			$storage->method($call)->willReturnCallback(function () use ($call): bool {
				$this->calls[] = $call;
				return true;
			});
		}
		return $storage;
	}

	private function promote(ExclusiveMoveWrapper $wrapper): void {
		$wrapper->acquireLock('target', ILockingProvider::LOCK_SHARED, $this->locks);
		$wrapper->changeLock('target', ILockingProvider::LOCK_EXCLUSIVE, $this->locks);
	}

	public function testTheExpectedMoveRunsTheCheckOnceAndGivesTheLockBack(): void {
		$source = $this->storage();
		$wrapper = $this->wrapper($source);
		$this->promote($wrapper);
		$this->assertTrue($wrapper->moveFromStorage($source, 'from', 'target'));
		$this->assertSame([1, true, true], [$this->checks, $wrapper->passed(), $this->locks->isLocked('target', ILockingProvider::LOCK_EXCLUSIVE)]);
		$wrapper->changeLock('target', ILockingProvider::LOCK_SHARED, $this->locks);
		$wrapper->releaseLock('target', ILockingProvider::LOCK_SHARED, $this->locks);
		$this->assertFalse($wrapper->disarm());
		$this->assertSame([], $this->locks->locks);
	}

	/** The View asks for the downgrade in its own `finally` and then releases a shared lock it never took. */
	public function testAFailedDowngradeLeavesTheRealLockToTheOperation(): void {
		$wrapper = $this->wrapper(null);
		$this->promote($wrapper);
		$this->locks->failOn = ['change-s target'];
		try {
			$wrapper->changeLock('target', ILockingProvider::LOCK_SHARED, $this->locks);
			$this->fail('The failure must surface');
		} catch (\RuntimeException) {
			$wrapper->releaseLock('target', ILockingProvider::LOCK_SHARED, $this->locks);
		}
		$this->assertTrue($wrapper->disarm());
	}

	/** @return iterable<string, array{\Closure(ExclusiveMoveWrapper, IStorage, IStorage): bool, bool}> */
	public static function others(): iterable {
		yield 'the same paths from another storage' => [static fn ($wrapper, $source, $other): bool => $wrapper->moveFromStorage($other, 'from', 'target'), true];
		yield 'the same paths inside the target storage' => [static fn ($wrapper): bool => $wrapper->rename('from', 'target'), true];
		yield 'another item onto the target' => [static fn ($wrapper, $source): bool => $wrapper->moveFromStorage($source, 'other', 'target'), true];
		yield 'the expected move before both locks are exclusive' => [static fn ($wrapper, $source): bool => $wrapper->moveFromStorage($source, 'from', 'target'), false];
	}

	#[DataProvider('others')]
	public function testAnotherCallNeitherMovesNorUsesTheCheck(\Closure $call, bool $promoted): void {
		$source = $this->storage();
		$wrapper = $this->wrapper($source);
		if ($promoted) {
			$this->promote($wrapper);
		}
		try {
			$call($wrapper, $source, $this->storage());
			$this->fail('The call is not the move of the operation');
		} catch (FolderMoveRefused) {
			$this->assertSame([0, [], false], [$this->checks, $this->calls, $wrapper->passed()]);
		}
	}

	public function testACallElsewhereGoesThrough(): void {
		$wrapper = $this->wrapper(null);
		$this->assertTrue($wrapper->rename('a', 'b'));
		$this->assertSame([0, ['rename']], [$this->checks, $this->calls]);
	}

	/** What was asked for on the target and never taken does not change who holds the real lock. */
	public function testTheRealLockIsStillToBeReleasedWhileTheMoveDidNotTakeItOver(): void {
		$this->assertTrue($this->wrapper(null)->disarm());
		$this->locks->locks = [];
		$wrapper = $this->wrapper(null);
		$wrapper->acquireLock('target', ILockingProvider::LOCK_SHARED, $this->locks);
		$this->assertTrue($wrapper->disarm());
	}
}
