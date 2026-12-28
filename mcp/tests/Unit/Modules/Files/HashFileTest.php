<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Hashing\FileDigests;
use OCA\Mcp\Modules\Files\Hashing\HashableFile;
use OCA\Mcp\Modules\Files\Hashing\HashFileHandler;
use OCA\Mcp\Modules\Files\Presentation\HashingMessages;
use OCA\Mcp\Modules\Files\Tools\HashFile;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** files_hash: known digests, change during the read, size limit, folders, scope and aliases, and no side effect on the file. */
final class HashFileTest extends TestCase {
	/** md5 of "abc". */
	private const MD5 = '900150983cd24fb0d6963f7d28e17f72';
	/** sha256 of "abc". */
	private const SHA256 = 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad';

	private Folder&MockObject $root;
	private FilesAccessGuard&MockObject $guard;
	/** @var array<string,Node> node per path below the root */
	private array $nodes = [];
	/** @var array<int,list<Node>> aliases per file id */
	private array $aliases = [];
	/** @var list<Node> nodes the gate hides */
	private array $hidden = [];
	/** @var array<string,Node> node a path resolves to from its second resolution on */
	private array $later = [];
	/** @var array<string,int> resolutions per path */
	private array $resolved = [];

	protected function setUp(): void {
		$this->guard = $this->createMock(FilesAccessGuard::class);
		$this->guard->method('isVisible')->willReturnCallback(fn (Node $node): bool => !in_array($node, $this->hidden, true));
		$this->guard->method('assertVisible')->willReturnCallback(function (Node $node): void {
			if (in_array($node, $this->hidden, true)) {
				throw new ToolFailure(CommonMessages::notFound());
			}
		});
		$this->root = $this->createMock(Folder::class);
		$this->root->method('isReadable')->willReturn(true);
		$this->root->method('get')->willReturnCallback(function (string $path): Node {
			$path = '/' . $path;
			$this->resolved[$path] = ($this->resolved[$path] ?? 0) + 1;
			if ($this->resolved[$path] > 1 && isset($this->later[$path])) {
				return $this->later[$path];
			}
			return $this->nodes[$path] ?? throw new \OCP\Files\NotFoundException();
		});
		$this->root->method('getById')->willReturnCallback(fn (int $id): array => $this->aliases[$id] ?? []);
		$this->root->method('getRelativePath')->willReturnCallback(fn (string $path): ?string => str_starts_with($path, '/alice/files/') ? substr($path, 12) : null);
	}

	/** The default answers both digests of a known content, computed from one read. */
	public function testComputesKnownDigestsOfTheContent(): void {
		$this->file('/docs/abc.txt', 'abc', 7);
		$result = $this->call(['path' => '/docs/abc.txt']);
		$this->assertSame(['md5' => ['value' => self::MD5, 'source' => 'computed'], 'sha256' => ['value' => self::SHA256, 'source' => 'computed']],
			$result['structuredContent']['hashes']);
		$this->assertSame('/docs/abc.txt', $result['structuredContent']['path']);
		$this->assertSame(3, $result['structuredContent']['size']);
		$this->assertStringContainsString(self::SHA256, $result['content'][0]['text']);
	}

	/** One algorithm asked is the only one answered. */
	public function testAnswersOnlyTheAlgorithmAsked(): void {
		$this->file('/abc.txt', 'abc', 7);
		$hashes = $this->call(['path' => '/abc.txt', 'algorithms' => ['sha256']])['structuredContent']['hashes'];
		$this->assertSame(['sha256' => ['value' => self::SHA256, 'source' => 'computed']], $hashes);
	}

	/** An empty file has the digests of the empty string. */
	public function testEmptyFileHasTheEmptyDigests(): void {
		$this->file('/empty.txt', '', 8);
		$hashes = $this->call(['path' => '/empty.txt'])['structuredContent']['hashes'];
		$this->assertSame(md5(''), $hashes['md5']['value']);
		$this->assertSame(hash('sha256', ''), $hashes['sha256']['value']);
	}

	/** Content larger than one read chunk is hashed whole. */
	public function testHashesContentAcrossChunks(): void {
		$content = str_repeat('0123456789abcdef', 200000);
		$this->file('/big.bin', $content, 9);
		$hashes = $this->call(['path' => '/big.bin'])['structuredContent']['hashes'];
		$this->assertSame(md5($content), $hashes['md5']['value']);
		$this->assertSame(hash('sha256', $content), $hashes['sha256']['value']);
	}

	/** A file above the limit is refused with the reason before it is opened. */
	public function testFileAboveTheLimitIsRefusedBeforeReading(): void {
		$file = $this->file('/abc.txt', 'abc', 7, opens: false);
		$this->expectExceptionObject(new ToolFailure(HashingMessages::tooLarge(2)));
		FileDigests::of($file, FileDigests::ALGORITHMS, 2);
	}

	/** Content that grows past the limit while read is refused, never hashed in part. */
	public function testContentGrowingPastTheLimitIsRefused(): void {
		$file = $this->file('/abc.txt', 'abc', 7, size: 2);
		$this->expectExceptionObject(new ToolFailure(HashingMessages::tooLarge(2)));
		FileDigests::of($file, FileDigests::ALGORITHMS, 2);
	}

	/** Bytes that differ from the admitted size refuse the answer. */
	public function testContentThatChangedSizeIsRefused(): void {
		$this->file('/abc.txt', 'abc', 7, size: 5);
		$this->assertRefused(['path' => '/abc.txt'], HashingMessages::changedDuringRead());
	}

	/** The limit of the tool is the constant of 512 MiB. */
	public function testLimitIsHalfAGibibyte(): void {
		$this->assertSame(512 * 1024 * 1024, FileDigests::MAX_BYTES);
		$this->file('/huge.iso', 'abc', 7, size: FileDigests::MAX_BYTES + 1, opens: false);
		$this->assertRefused(['path' => '/huge.iso'], HashingMessages::tooLarge(FileDigests::MAX_BYTES));
	}

	/** A folder is refused as not a file. */
	public function testFolderIsRefused(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('isReadable')->willReturn(true);
		$this->nodes['/docs'] = $folder;
		$this->assertRefused(['path' => '/docs'], CommonMessages::notAFile());
		$this->assertRefused(['path' => '/'], CommonMessages::notAFile());
	}

	/** A file the gate hides on its path, or a missing one, answers like a missing file. */
	public function testHiddenOrMissingFileIsNotFound(): void {
		$this->hidden[] = $this->file('/secret.txt', 'abc', 7, opens: false);
		$this->assertRefused(['path' => '/secret.txt'], CommonMessages::notFound());
		$this->assertRefused(['path' => '/missing.txt'], CommonMessages::notFound());
	}

	/** A clean path is refused while another alias of the same file is hidden. */
	public function testHiddenAliasRefusesTheCleanPath(): void {
		$file = $this->file('/Team/abc.txt', 'abc', 7, opens: false);
		$alias = $this->alias($file, 7, '/alice/files/Excluded/abc.txt');
		$this->hidden[] = $alias;
		$this->assertRefused(['path' => '/Team/abc.txt'], CommonMessages::notFound());
	}

	/** Visible readable aliases all pass. */
	public function testEveryVisibleAliasAdmitsTheFile(): void {
		$file = $this->file('/Team/abc.txt', 'abc', 7);
		$this->alias($file, 7, '/alice/files/Shared/abc.txt');
		$this->assertSame(self::MD5, $this->call(['path' => '/Team/abc.txt'])['structuredContent']['hashes']['md5']['value']);
	}

	/** An unreadable alias, or one outside the actor's root, refuses the file. */
	public function testUnreadableOrForeignAliasRefusesTheFile(): void {
		$file = $this->file('/a.txt', 'abc', 7, opens: false);
		$this->alias($file, 7, '/alice/files/b.txt', readable: false);
		$this->assertRefused(['path' => '/a.txt'], CommonMessages::notFound());
		$other = $this->file('/c.txt', 'abc', 8, opens: false);
		$this->alias($other, 8, '/bob/files/c.txt');
		$this->assertRefused(['path' => '/c.txt'], CommonMessages::notFound());
	}

	/**
	 * A file whose etag, modification time or size changed during the read answers no hash.
	 *
	 * @param string $etag etag after the read
	 * @param int $mtime modification time after the read
	 * @param int $size size after the read
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('changedStates')]
	public function testFileChangedDuringTheReadIsRefused(string $etag, int $mtime, int $size): void {
		$this->file('/abc.txt', 'abc', 7);
		$this->later['/abc.txt'] = $this->snapshot(7, $etag, $mtime, $size);
		$this->assertRefused(['path' => '/abc.txt'], HashingMessages::changedDuringRead());
	}

	/** @return iterable<string,array{string,int,int}> etag, mtime and size seen after the read */
	public static function changedStates(): iterable {
		yield 'etag' => ['etag-other', 1000, 3];
		yield 'mtime' => ['etag-7', 1001, 3];
		yield 'size' => ['etag-7', 1000, 4];
	}

	/** An unchanged second resolution keeps the answer, which is always computed even with a stored checksum. */
	public function testUnchangedFileIsAnsweredFromItsContentOnly(): void {
		$this->file('/abc.txt', 'abc', 7, checksum: 'MD5:' . str_repeat('a', 32) . ' SHA256:' . str_repeat('b', 64));
		$this->later['/abc.txt'] = $this->snapshot(7, 'etag-7', 1000, 3);
		$result = $this->call(['path' => '/abc.txt'])['structuredContent'];
		$this->assertSame(['value' => self::MD5, 'source' => 'computed'], $result['hashes']['md5']);
		$this->assertSame(['value' => self::SHA256, 'source' => 'computed'], $result['hashes']['sha256']);
		$this->assertSame(1000, $result['mtime']);
	}

	/** A stream that fails in the middle of the read is closed, and the failure answers no hash. */
	public function testStreamIsClosedWhenTheReadFails(): void {
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($this->createStub(\OCP\Files\Storage\IStorage::class));
		$file->method('getSize')->willReturn(10);
		stream_wrapper_register('mcp-hash-failing', FailingHashStream::class);
		try {
			FailingHashStream::$closed = false;
			$file->method('fopen')->willReturnCallback(static fn () => fopen('mcp-hash-failing://x', 'r'));
			try {
				FileDigests::of($file, FileDigests::ALGORITHMS);
				$this->fail('a failing read answered a hash');
			} catch (\RuntimeException $failure) {
				$this->assertSame('storage gone', $failure->getMessage());
			}
			$this->assertTrue(FailingHashStream::$closed, 'the native stream is closed on failure');
		} finally {
			stream_wrapper_unregister('mcp-hash-failing');
		}
	}

	/** Another file put at the same path during the read (same path, another id) answers no hash. */
	public function testFileReplacedAtTheSamePathIsRefused(): void {
		$this->file('/abc.txt', 'abc', 7);
		$replacement = $this->snapshot(8, 'etag-7', 1000, 3, '/alice/files/abc.txt');
		$this->aliases[8] = [$replacement];
		$this->later['/abc.txt'] = $replacement;
		$this->assertRefused(['path' => '/abc.txt'], HashingMessages::changedDuringRead());
	}

	/** A replacement the gate hides answers like a missing file, never with a hash. */
	public function testHiddenReplacementIsNotFound(): void {
		$this->file('/abc.txt', 'abc', 7);
		$replacement = $this->snapshot(8, 'etag-8', 1000, 3, '/alice/files/abc.txt');
		$this->aliases[8] = [$replacement];
		$this->hidden[] = $replacement;
		$this->later['/abc.txt'] = $replacement;
		$this->assertRefused(['path' => '/abc.txt'], CommonMessages::notFound());
	}

	/** The admission after the read drops the gate's caches first. */
	public function testSecondAdmissionClearsTheGateCache(): void {
		$this->file('/abc.txt', 'abc', 7);
		$this->guard->expects($this->once())->method('clearCache');
		$this->call(['path' => '/abc.txt']);
	}

	/** A file without read permission answers like a missing one. */
	public function testUnreadableFileIsNotFound(): void {
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($this->createStub(\OCP\Files\Storage\IStorage::class));
		$file->method('isReadable')->willReturn(false);
		$file->expects($this->never())->method('fopen');
		$this->nodes['/locked.txt'] = $file;
		$this->assertRefused(['path' => '/locked.txt'], CommonMessages::notFound());
	}

	/** The definition is a read of files under files.read with the two algorithms. */
	public function testDefinitionIsAFilesRead(): void {
		$definition = HashFile::definition()->toArray();
		$this->assertSame('files_hash', $definition['name']);
		$this->assertSame('files', $definition['module']);
		$this->assertSame('read', $definition['operation']);
		$this->assertSame(['path'], $definition['inputSchema']['required']);
		$this->assertSame(['md5', 'sha256'], $definition['inputSchema']['properties']['algorithms']['items']['enum']);
		$this->assertFalse($definition['inputSchema']['additionalProperties']);
	}

	/**
	 * A file node that refuses every change, with the given content.
	 *
	 * @param string $path path below the actor's root
	 * @param string $content bytes its stream gives
	 * @param int $id native file id
	 * @param string $checksum native file cache checksum
	 * @param int|null $size size it reports; the content length by default
	 * @param bool $opens whether the test expects it to be read
	 * @param \OCP\Files\Storage\IStorage|null $storage Optional source mount.
	 * @return File&MockObject the file, its own only alias
	 */
	private function file(string $path, string $content, int $id, string $checksum = '', ?int $size = null, bool $opens = true, ?\OCP\Files\Storage\IStorage $storage = null): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage ?? $this->createStub(\OCP\Files\Storage\IStorage::class));
		$file->method('getId')->willReturn($id);
		$file->method('getPath')->willReturn('/alice/files' . $path);
		$file->method('getSize')->willReturn($size ?? strlen($content));
		$file->method('getChecksum')->willReturn($checksum);
		$file->method('getEtag')->willReturn('etag-' . $id);
		$file->method('getMimetype')->willReturn('text/plain');
		$file->method('getMTime')->willReturn(1000);
		$file->method('isReadable')->willReturn(true);
		$file->expects($opens ? $this->once() : $this->never())->method('fopen')->with('r')->willReturnCallback(function () use ($content) {
			$stream = fopen('php://memory', 'w+b');
			fwrite($stream, $content);
			rewind($stream);
			return $stream;
		});
		foreach (['putContent', 'touch', 'delete', 'move', 'copy', 'lock', 'unlock'] as $write) {
			$file->expects($this->never())->method($write);
		}
		$this->nodes[$path] = $file;
		$this->aliases[$id] = [$file];
		return $file;
	}

	/**
	 * The same file as resolved again after the read.
	 *
	 * @param int $id native file id
	 * @param string $etag etag it reports
	 * @param int $mtime modification time it reports
	 * @param int $size size it reports
	 * @param string|null $absolute its absolute path; the first alias of the id by default
	 * @return File&MockObject a readable, never opened resolution that is its own alias
	 */
	private function snapshot(int $id, string $etag, int $mtime, int $size, ?string $absolute = null): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($this->createStub(\OCP\Files\Storage\IStorage::class));
		$file->method('getId')->willReturn($id);
		$file->method('getPath')->willReturn($absolute ?? $this->aliases[$id][0]->getPath());
		$file->method('getEtag')->willReturn($etag);
		$file->method('getMTime')->willReturn($mtime);
		$file->method('getSize')->willReturn($size);
		$file->method('isReadable')->willReturn(true);
		$file->expects($this->never())->method('fopen');
		return $file;
	}

	/**
	 * @param File $file the file it is an alias of
	 * @param int $id native file id
	 * @param string $absolute absolute path of the alias
	 * @param bool $readable whether the alias is readable
	 * @return File&MockObject the extra alias
	 */
	private function alias(File $file, int $id, string $absolute, bool $readable = true): File&MockObject {
		$alias = $this->createMock(File::class);
		$alias->method('getId')->willReturn($id);
		$alias->method('getPath')->willReturn($absolute);
		$alias->method('isReadable')->willReturn($readable);
		$alias->expects($this->never())->method('fopen');
		$this->aliases[$id] = [$file, $alias];
		return $alias;
	}

	/**
	 * @param array<string,mixed> $arguments tool arguments, algorithms defaulted like the validator does
	 * @return array<string,mixed> the tool result
	 */
	private function call(array $arguments): array {
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('alice')->willReturn($this->root);
		$tool = new HashFile(new HashFileHandler(new FilesCallContext($rootFolder, $this->guard), new HashableFile($this->guard)));
		return $tool->execute($arguments + ['algorithms' => FileDigests::ALGORITHMS], new ToolContext('alice'));
	}

	/** @param array<string,mixed> $arguments tool arguments @param string $message expected refusal */
	private function assertRefused(array $arguments, string $message): void {
		try {
			$this->call($arguments);
			$this->fail('files_hash answered instead of refusing');
		} catch (ToolFailure $failure) {
			$this->assertSame($message, $failure->getMessage());
		}
	}
	/** Hashing checks the same share attribute before it opens the source bytes. */
	public function testDownloadDisabledShareIsNotHashed(): void {
		$attributes = $this->createMock(\OCP\Share\IAttributes::class);
		$attributes->method('getAttribute')->with('permissions', 'download')->willReturnCallback(static fn (): bool => false);
		$sourceShare = $this->createMock(\OCP\Share\IShare::class);
		$sourceShare->method('getAttributes')->willReturn($attributes);
		$storage = $this->createMock(\OCP\Files\Storage\ISharedStorage::class);
		$storage->method('instanceOfStorage')->with(\OCP\Files\Storage\ISharedStorage::class)->willReturn(true);
		$storage->method('getShare')->willReturn($sourceShare);
		$this->file('/restricted.txt', 'fixture', 42, opens: false, storage: $storage);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('Downloading the contents of this file is not allowed.');
		$this->call(['path' => '/restricted.txt']);
	}

}

/** A native stream that fails on its first read and records that it was closed. */
final class FailingHashStream {
	/** Whether the last stream was closed. */
	public static bool $closed = false;
	/** @var resource|null stream context PHP sets on wrappers */
	public $context;

	/** @return bool opened */
	public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool {
		return true;
	}

	/** @return string never: the storage fails */
	public function stream_read(int $count): string {
		throw new \RuntimeException('storage gone');
	}

	/** @return bool not at the end */
	public function stream_eof(): bool {
		return false;
	}

	/** Records the close. */
	public function stream_close(): void {
		self::$closed = true;
	}
}
