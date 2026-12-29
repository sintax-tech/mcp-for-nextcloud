<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Reading;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Reading\HeldFile;
use OCA\Mcp\Platform\FileAccess\{ActorRoot, AttachmentFiles, CommonMessages};
use OCP\Files\{File, Folder, IRootFolder, Node};
use OCP\{IUser, IUserSession};
use OCP\Lock\{ILockingProvider, LockedException};
use PHPUnit\Framework\TestCase;

/** The file is compared, locked, compared again and always released, whatever the work does. */
final class HeldFileTest extends TestCase {
	private const SNAPSHOT = ['path' => 'a.csv', 'id' => 7, 'etag' => 'one', 'size' => 3];

	/** @var list<string> what happened, in order */
	private array $steps = [];
	/** @var array<int, string|ToolFailure> ETag, or refusal, of each reading of the metadata; "one" after the last */
	private array $readings = [];

	/** @return void The work runs between the lock and its release, over the approved file. */
	public function testTheWorkRunsOverTheLockedFile(): void {
		$result = $this->held()->while('alice', self::SNAPSHOT, $this->work());
		self::assertSame(['result' => 'done', 'unchanged' => true], $result);
		self::assertSame(['inspect', 'lock', 'inspect', 'work', 'inspect', 'unlock'], $this->steps);
	}

	/** @return void Another file, before or after the lock, keeps the work from running. */
	public function testAnotherFileNeverRuns(): void {
		foreach ([[['two'], ['inspect']], [['one', 'two'], ['inspect', 'lock', 'inspect', 'unlock']]] as [$readings, $steps]) {
			$this->assertRefused(CommonMessages::conflict(), $steps, $readings);
		}
		$this->assertRefused(CommonMessages::notFound(), ['inspect', 'lock', 'inspect', 'unlock'], ['one', new ToolFailure(CommonMessages::notFound())]);
	}

	/** @return void A file someone is writing to is busy, and a folder is no file. */
	public function testABusyFileAndAFolderAreRefused(): void {
		$this->assertRefused(CommonMessages::locked(), ['inspect'], [], $this->file(new LockedException('a.csv')));
		$this->assertRefused(CommonMessages::notFound(), ['inspect'], [], $this->createStub(Folder::class));
	}

	/** @return void What changed below Nextcloud, or can no longer be read, is told with the answer of the work. */
	public function testAChangeUnderneathIsTold(): void {
		foreach (['two', new ToolFailure(CommonMessages::notFound())] as $after) {
			$this->steps = [];
			$this->readings = ['one', 'one', $after];
			self::assertSame(['result' => 'done', 'unchanged' => false], $this->held()->while('alice', self::SNAPSHOT, $this->work()));
			self::assertSame('unlock', end($this->steps));
		}
	}

	/** @return void A failure of the work goes through and the lock does not stay. */
	public function testAFailureOfTheWorkReleasesTheFile(): void {
		try {
			$this->held()->while('alice', self::SNAPSHOT, static fn () => throw new \DomainException('broken'));
			self::fail('The failure was swallowed.');
		} catch (\DomainException) {
			self::assertSame(['inspect', 'lock', 'inspect', 'unlock'], $this->steps);
		}
	}

	/** @return void A release that fails does not hide what the work did. */
	public function testAFailedReleaseKeepsTheAnswer(): void {
		$file = $this->file(null, new \RuntimeException('no lock'));
		self::assertSame('done', $this->held($file)->while('alice', self::SNAPSHOT, $this->work())['result']);
	}

	/**
	 * @param string $message expected answer
	 * @param list<string> $steps what may have happened
	 * @param list<string|ToolFailure> $readings metadata readings
	 * @param Node|null $node other node at the path
	 * @return void
	 */
	private function assertRefused(string $message, array $steps, array $readings, ?Node $node = null): void {
		$this->steps = [];
		$this->readings = $readings;
		try {
			$this->held($node)->while('alice', self::SNAPSHOT, $this->work());
			self::fail('The work ran.');
		} catch (ToolFailure $failure) {
			self::assertSame($message, $failure->getMessage());
			self::assertSame($steps, $this->steps);
		}
	}

	/** @return \Closure(): string */
	private function work(): \Closure {
		return function (): string {
			$this->steps[] = 'work';
			return 'done';
		};
	}

	/** @param \Throwable|null $lock failure of the lock @param \Throwable|null $unlock failure of its release @return File */
	private function file(?\Throwable $lock = null, ?\Throwable $unlock = null): File {
		$file = $this->createMock(File::class);
		$file->method('lock')->with(ILockingProvider::LOCK_SHARED)->willReturnCallback(function () use ($lock): void {
			if ($lock !== null) throw $lock;
			$this->steps[] = 'lock';
		});
		$file->method('unlock')->with(ILockingProvider::LOCK_SHARED)->willReturnCallback(function () use ($unlock): void {
			$this->steps[] = 'unlock';
			if ($unlock !== null) throw $unlock;
		});
		return $file;
	}

	/** @param Node|null $node node at the path, a file by default @return HeldFile */
	private function held(?Node $node = null): HeldFile {
		$files = $this->createStub(AttachmentFiles::class);
		$files->method('inspect')->willReturnCallback(function (): array {
			$this->steps[] = 'inspect';
			$etag = array_shift($this->readings) ?? 'one';
			if ($etag instanceof ToolFailure) throw $etag;
			return [array_replace(self::SNAPSHOT, ['etag' => $etag])];
		});
		$folder = $this->createStub(Folder::class);
		$folder->method('getPath')->willReturn('/alice/files');
		$folder->method('get')->willReturn($node ?? $this->file());
		$roots = $this->createStub(IRootFolder::class);
		$roots->method('getUserFolder')->willReturn($folder);
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return new HeldFile($files, new ActorRoot($roots, $session));
	}
}
