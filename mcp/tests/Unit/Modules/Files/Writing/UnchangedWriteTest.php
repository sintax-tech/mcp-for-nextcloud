<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Writing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Backups\UnverifiedCopy;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Modules\Files\Writing\{ExpectedFile, PreWriteCheck, UncheckedWrite, UnchangedWrite};
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCP\Files\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A file is overwritten only while its id, ETag and bytes are the expected ones, before the write and under the server's lock. */
final class UnchangedWriteTest extends TestCase {
	private const NODE = '/alice/files/Doc/a.bin';
	private FakeTree $tree;
	private UnchangedWrite $writes;

	/** Adds the file. */
	protected function setUp(): void {
		$this->tree = new FakeTree($this, '/alice/files');
		$this->tree->addFile(self::NODE, 'old');
		$this->writes = $this->tree->unchangedWrite();
	}

	/** @return array<string, array{bool, string, bool}> a stream or a string, what changes, and when */
	public static function changes(): array {
		$cases = [];
		foreach (['string' => false, 'stream' => true] as $kind => $stream) {
			foreach (['etag', 'bytes', 'id', 'gone'] as $what) {
				$cases["$kind, $what before the write"] = [$stream, $what, false];
				$cases["$kind, $what between the check and the lock"] = [$stream, $what, true];
			}
		}
		return $cases;
	}

	/**
	 * @param bool $stream whether the content is a stream
	 * @param string $what what another client changes
	 * @param bool $late whether it changes only once the native write started
	 * @return void a conflict, and the bytes of the other client stay
	 */
	#[DataProvider('changes')]
	public function testAChangedFileIsNeverOverwritten(bool $stream, string $what, bool $late): void {
		$file = $this->file();
		$expected = ExpectedFile::holding($file, 'old');
		$change = function () use ($what): void {
			match ($what) {
				'etag' => $this->tree->nodes[self::NODE] = ['etag' => 'theirs', 'content' => 'theirs'] + $this->tree->nodes[self::NODE],
				// A second write in the same second keeps the ETag in Nextcloud.
				'bytes' => $this->tree->nodes[self::NODE]['content'] = 'hey',
				'id' => $this->tree->nodes[self::NODE]['id'] = 9999,
				'gone' => $this->tree->beforeGet = static fn () => throw new \OCP\Files\NotFoundException(),
			};
		};
		$late ? $this->tree->beforeWrite = $change : $change();
		$before = $this->tree->nodes;
		try {
			$this->writes->put($this->tree->rootFolder(), '/Doc/a.bin', $file, $expected, $stream ? $this->stream('mine') : 'mine', '');
			self::fail('The changed file was overwritten');
		} catch (ToolFailure $e) {
			self::assertSame(CommonMessages::conflict(), $e->getMessage());
		}
		self::assertSame($late ? ['etag' => 'theirs', 'bytes' => 'hey'][$what] ?? 'old' : $before[self::NODE]['content'], $this->tree->nodes[self::NODE]['content']);
		self::assertSame([], $this->tree->ops);
	}

	/** @return void when the check itself fails under the lock, where the server swallows exceptions, nothing is written */
	public function testAFailedCheckUnderTheLockRefuses(): void {
		$file = $this->file();
		$expected = ExpectedFile::holding($file, 'old');
		$this->tree->beforeWrite = function (): void {
			$this->tree->beforeGet = static fn () => throw new \RuntimeException('database');
		};
		try {
			$this->writes->put($this->tree->rootFolder(), '/Doc/a.bin', $file, $expected, 'mine', '');
			self::fail('Written without a check');
		} catch (ToolFailure $e) {
			self::assertSame(CommonMessages::conflict(), $e->getMessage());
		}
		self::assertSame('old', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void an unchanged file is written once, and the check does not stay armed for a later write */
	public function testUnchangedFileIsWritten(): void {
		$file = $this->file();
		$expected = ExpectedFile::holding($file, 'old');
		$this->writes->put($this->tree->rootFolder(), '/Doc/a.bin', $file, $expected, $this->stream('mine'), '');
		self::assertSame(['mine', ['write ' . self::NODE]], [$this->tree->nodes[self::NODE]['content'], $this->tree->ops]);
		$file->putContent('a later write of someone else');
		self::assertSame('a later write of someone else', $this->tree->nodes[self::NODE]['content']);
	}

	/** @return void without the native locking the comparison protects nothing, so the write is refused beforehand */
	public function testNoNativeLockingIsARefusal(): void {
		$file = $this->file();
		$this->writes->assertLocking($file);
		foreach (['filelocking.enabled off' => 'fileLocking', 'storage without locks' => 'supportsLocking'] as $case => $flag) {
			$this->tree->$flag = false;
			try {
				$this->writes->assertLocking($this->file());
				self::fail($case);
			} catch (ToolFailure $e) {
				self::assertSame(EditingMessages::lockingUnavailable(), $e->getMessage(), $case);
			}
			$this->tree->$flag = true;
		}
	}

	/** @return void a server that writes without asking the check never answers as a checked write */
	public function testAWriteWithoutTheSignalIsNotASuccess(): void {
		$file = $this->file();
		$this->tree->writeSignal = false;
		$this->expectException(UncheckedWrite::class);
		$this->writes->put($this->tree->rootFolder(), '/Doc/a.bin', $file, ExpectedFile::holding($file, 'old'), 'mine', '');
	}

	/** @return array<string, array{string|null}> what is left of the copy when the write starts */
	public static function brokenCopies(): array {
		return ['other bytes' => ['dlo'], 'cut' => ['ol'], 'gone' => [null]];
	}

	/**
	 * @param string|null $left bytes left in the copy, null when it is gone
	 * @return void the original is kept, because nothing else would keep it
	 */
	#[DataProvider('brokenCopies')]
	public function testAnInvalidCopyStopsTheWrite(?string $left): void {
		$copy = '/alice/files/MCP backups/a.bin';
		$this->tree->addFile($copy, 'old');
		$file = $this->file();
		$this->tree->beforeWrite = function () use ($copy, $left): void {
			if ($left === null) {
				unset($this->tree->nodes[$copy]);
			} else {
				$this->tree->nodes[$copy]['content'] = $left;
			}
		};
		try {
			$this->writes->put($this->tree->rootFolder(), '/Doc/a.bin', $file, ExpectedFile::holding($file, 'old'), 'mine', '/MCP backups/a.bin');
			self::fail('Written without a valid copy');
		} catch (UnverifiedCopy) {
			self::assertSame('old', $this->tree->nodes[self::NODE]['content']);
		}
	}

	/** @return void a write of another path in the middle is not judged by this check */
	public function testOtherPathsAreNotVetoed(): void {
		$this->tree->addFile('/alice/files/Doc/b.bin', 'b');
		$other = $this->tree->node('/alice/files/Doc/b.bin');
		(new PreWriteCheck())->during('/Doc/a.bin', static fn (): bool => false, static fn () => $other->putContent('new'));
		self::assertSame('new', $this->tree->nodes['/alice/files/Doc/b.bin']['content']);
	}

	/** @return void a storage failure of an unchanged file stays what it is */
	public function testStorageFailureIsNotAConflict(): void {
		$file = $this->file();
		$this->tree->writeFailure = new \RuntimeException('disk');
		$this->expectExceptionMessage('disk');
		$this->writes->put($this->tree->rootFolder(), '/Doc/a.bin', $file, ExpectedFile::holding($file, 'old'), 'mine', '');
	}

	/** @return File the file */
	private function file(): File {
		$node = $this->tree->node(self::NODE);
		self::assertInstanceOf(File::class, $node);
		return $node;
	}

	/**
	 * @param string $bytes content
	 * @return resource a rewound stream over it
	 */
	private function stream(string $bytes) {
		$stream = fopen('php://memory', 'w+');
		fwrite($stream, $bytes);
		rewind($stream);
		return $stream;
	}
}
