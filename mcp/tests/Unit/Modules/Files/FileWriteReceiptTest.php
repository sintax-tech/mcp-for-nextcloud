<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Files_Versions\Versions\FakeVersion;
use OCA\Files_Versions\Versions\FakeVersionManager;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Activity\WriteOutcome;
use OCA\Mcp\Mcp\Activity\WriteOutcomeReader;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Backups\FileBackup;
use OCA\Mcp\Modules\Files\Integration\VersionRestore;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Modules\Files\Writing\ContentCommit;
use OCA\Mcp\Modules\Files\Writing\ContentTypeGate;
use OCA\Mcp\Modules\Files\Writing\ExpectedFile;
use OCA\Mcp\Modules\Files\Writing\PreWriteCheck;
use OCA\Mcp\Modules\Files\Writing\UnchangedWrite;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Tests\Unit\Tools\FakeLockingStorage;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ILockingStorage;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/** Real commit, access-description and failure mapping distinguish a completed write from its unreadable receipt. */
final class FileWriteReceiptTest extends TestCase {
	private const COPY = '/MCP backups/note.txt.bak';
	private const UNCONFIRMED = 'The file was written, but its current state could not be confirmed. Check Files before trying again; nothing was retried or rolled back.';

	/** @var string Bytes observed on the native file double. */
	private string $bytes = 'before';
	/** @var string|null Bytes copied before the write, null when MCP copies are suspended. */
	private ?string $copied = null;
	/** @var int Successful native writes, independent of receipt construction. */
	private int $writes = 0;
	/** @var bool Policy can hide the file after its write. */
	private bool $hidden = false;

	/** @return iterable<string,array{string,string,bool,bool}> Operation, failing metadata, NotFound control, suspension. */
	public static function failures(): iterable {
		foreach (['content', 'restore current version', 'restore stored version'] as $operation) {
			foreach (['getOwner', 'getStorage'] as $method) {
				foreach ([false, true] as $missing) {
					foreach ([false, true] as $suspended) {
						yield sprintf('%s %s missing=%s suspended=%s', $operation, $method, $missing ? 'yes' : 'no', $suspended ? 'yes' : 'no') => [$operation, $method, $missing, $suspended];
					}
				}
			}
		}
	}

	/**
	 * An exception from real NodeAccessInfo happens after one write; the copy survives and no retry or deletion occurs.
	 * @param string $operation Content commit or either version restore.
	 * @param string $method Native metadata accessor that throws only after the write.
	 * @param bool $missing Preserve the existing NotFound wording instead of changing it to the generic uncertainty.
	 * @param bool $suspended The administrator suspended MCP copies with native versioning active.
	 * @return void
	 */
	#[DataProvider('failures')]
	public function testCompletedWriteWithUnreadableReceiptIsNotReportedAsFailed(string $operation, string $method, bool $missing, bool $suspended): void {
		$error = $missing ? new NotFoundException('private storage detail') : new RuntimeException('private storage detail');
		[$run] = $this->operation($operation, $method, $error, $suspended);
		$failure = $this->failure($run);
		self::assertSame(($missing ? CommonMessages::notFound() : self::UNCONFIRMED) . ' ' . EditingMessages::originalKept($suspended ? '' : self::COPY), $failure->getMessage());
		self::assertSame('after', $this->bytes);
		self::assertSame($suspended ? null : 'before', $this->copied);
		self::assertSame(1, $this->writes);
		self::assertStringNotContainsString('private storage detail', $failure->getMessage());
	}

	/**
	 * A lock raised by receipt metadata cannot change the completed write into a failed attempt.
	 * @param string $operation Native effect path.
	 * @return void
	 */
	#[DataProvider('operations')]
	public function testLockAfterTheWriteReportsAnUnconfirmedReceipt(string $operation): void {
		[$run] = $this->operation($operation, 'getOwner', new LockedException('/private/storage'));
		self::assertSame(EditingMessages::writeUnconfirmed(self::COPY), $this->failure($run)->getMessage());
		self::assertSame('after', $this->bytes);
		self::assertSame('before', $this->copied);
		self::assertSame(1, $this->writes);
	}

	/**
	 * An unreadable policy keeps its 503 and is marked as coming after the write.
	 * @param string $operation Native effect path.
	 * @return void
	 */
	#[DataProvider('operations')]
	public function testAnUnreadablePolicyAfterTheWriteIsMarked(string $operation): void {
		[$run] = $this->operation($operation, 'getOwner', new PolicyUnavailable('Policy'));
		try {
			$run();
			self::fail('the policy failure was lost');
		} catch (PolicyUnavailable $failure) {
			self::assertSame(['Policy', true], [$failure->getMessage(), $failure->uncertain]);
		}
		self::assertSame(1, $this->writes);
	}

	/**
	 * The copy already exists when the scope stops being readable before the write: still a 503, marked as an effect.
	 * @param string $operation Native effect path.
	 * @return void
	 */
	#[DataProvider('operations')]
	public function testAnUnreadablePolicyAfterTheCopyIsMarked(string $operation): void {
		foreach ([false, true] as $suspended) {
			$this->copied = null;
			[$run, $backup] = $this->operation($operation, 'getOwner', new RuntimeException('unused'), $suspended, expectWrite: false);
			$backup->method('assertWritablePath')->willThrowException(new PolicyUnavailable('Policy'));
			try {
				$run();
				self::fail('the policy failure was lost');
			} catch (PolicyUnavailable $failure) {
				self::assertSame(['Policy', 503, !$suspended], [$failure->getMessage(), $failure->getCode(), $failure->uncertain]);
				self::assertSame($suspended ? WriteOutcome::Nothing : WriteOutcome::Incomplete, (new WriteOutcomeReader())->failure($failure));
			}
			self::assertSame(0, $this->writes);
		}
	}

	/** @return iterable<string,array{string}> All effect paths share the receipt-failure policy. */
	public static function operations(): iterable {
		foreach (['content', 'restore current version', 'restore stored version'] as $operation) {
			yield $operation => [$operation];
		}
	}

	/**
	 * A copy of a file hidden during its write must never be named by the receipt failure.
	 * @param string $operation Native effect path.
	 * @return void
	 */
	#[DataProvider('operations')]
	public function testHiddenFileStillGetsOnlyNotFound(string $operation): void {
		[$run] = $this->operation($operation, 'getOwner', new RuntimeException('private storage detail'));
		$this->hidden = true;
		self::assertSame(CommonMessages::notFound(), $this->failure($run)->getMessage());
		self::assertSame('after', $this->bytes);
		self::assertSame('before', $this->copied);
		self::assertSame(1, $this->writes);
	}

	/**
	 * A failure before the effect retains the existing failed-write answer and leaves both originals intact.
	 * @param string $operation Native effect path.
	 * @return void
	 */
	#[DataProvider('operations')]
	public function testFailureBeforeTheWriteDoesNotClaimItCompleted(string $operation): void {
		[$run, $backup] = $this->operation($operation, 'getOwner', new RuntimeException('unused'), expectWrite: false);
		$backup->method('assertWritablePath')->willThrowException(new RuntimeException('private preparation detail'));
		self::assertSame(EditingMessages::writeFailed(self::COPY), $this->failure($run)->getMessage());
		self::assertSame('before', $this->bytes);
		self::assertSame('before', $this->copied);
		self::assertSame(0, $this->writes);
	}

	/**
	 * Build only native file, backup and version-manager doubles; commit, NodeAccessInfo and error mapping stay real.
	 * @param string $operation Content commit, or restore of the listed current or of a stored version.
	 * @param string $method Accessor whose failure reproduces the unreadable receipt.
	 * @param \Throwable $error Exception raised by that accessor.
	 * @param bool $suspended Whether the configured copy path is empty.
	 * @param bool $expectWrite Whether preparation is expected to reach the native effect.
	 * @return array{\Closure():array<string,mixed>,FileBackup} Effect and pre-write-copy collaborator.
	 */
	private function operation(string $operation, string $method, \Throwable $error, bool $suspended = false, bool $expectWrite = true): array {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn('note.txt');
		$file->method('getEtag')->willReturn('after-etag');
		$file->method('getMTime')->willReturn(2);
		$file->method('getSize')->willReturnCallback(fn () => strlen($this->bytes));
		$file->method('isReadable')->willReturn(true);
		$file->method('fopen')->willReturnCallback(fn () => fopen('data://text/plain,' . rawurlencode($this->bytes), 'r'));
		$file->expects(self::never())->method('delete');
		$file->expects($expectWrite ? self::once() : self::never())->method('putContent')->willReturnCallback(function ($content): void {
			// The View asks its listeners under the shared lock, before the bytes change.
			$run = true;
			\OC_Hook::emit('OC_Filesystem', 'write', ['path' => '/note.txt', 'run' => &$run]);
			self::assertTrue($run, 'the unchanged original with its copy is not vetoed');
			$this->bytes = is_resource($content) ? stream_get_contents($content) : $content;
			++$this->writes;
		});
		$owner = $this->createMock(IUser::class);
		$storage = $this->createMock(FakeLockingStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(static fn (string $class): bool => $class === ILockingStorage::class);
		$file->method($method)->willReturnCallback(function () use ($error, $method, $storage): IStorage {
			if ($method === 'getStorage' && $this->writes === 0) {
				return $storage;
			}
			self::assertSame(1, $this->writes, 'metadata failure is reached only after the native write');
			throw $error;
		});
		if ($method === 'getStorage') {
			$file->method('getOwner')->willReturn($owner);
		} else {
			$file->method('getStorage')->willReturn($storage);
		}
		$root = $this->createMock(Folder::class);
		$kept = $this->createMock(File::class);
		$kept->method('fopen')->willReturnCallback(fn () => fopen('data://text/plain,' . rawurlencode((string)$this->copied), 'r'));
		$kept->method('getStorage')->willReturn($storage);
		$root->method('get')->willReturnMap([['note.txt', $file], [ltrim(self::COPY, '/'), $kept]]);
		$root->expects(self::never())->method('delete');
		$backup = $this->createMock(FileBackup::class);
		$backup->expects(self::once())->method('prepare')->willReturnCallback(function () use ($suspended): string {
			$this->copied = $suspended ? null : $this->bytes;
			return $suspended ? '' : self::COPY;
		});
		$guard = $this->createMock(FilesAccessGuard::class);
		$guard->method('isVisible')->willReturnCallback(fn () => $this->writes === 0 || !$this->hidden);
		$guard->method('assertVisible')->willReturnCallback(function (): void {
			if ($this->writes > 0 && $this->hidden) {
				throw new ToolFailure(CommonMessages::notFound());
			}
		});
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->with('alice')->willReturn($owner);
		$access = new NodeAccessInfo($users);
		$types = $this->createMock(ContentTypeGate::class);
		if ($operation === 'content') {
			$commit = new ContentCommit($types, $access, $this->checkedWrites(), visibilityGuard: $guard);
			return [fn () => $commit->commit($backup, $root, 'alice', $file, '/note.txt', 'after', null, 'before', ExpectedFile::holding($file, 'before')), $backup];
		}
		require_once dirname(__DIR__, 2) . '/Tools/Files/Stubs/versions_api.php';
		$revision = $operation === 'restore current version' ? '2' : '1';
		$version = (new FakeVersion($revision, 1, 5, 'text/plain', 'note.txt'))->withContent('after');
		$manager = FakeVersionManager::with([$version]);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with('OCA\Files_Versions\Versions\IVersionManager')->willReturn($manager);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$restore = new VersionRestore($apps, $users, $types, $access, $container, $this->checkedWrites(), visibilityGuard: $guard);
		return [fn () => $restore->restore($root, $file, '/note.txt', $revision, 'alice', $backup), $backup];
	}

	/** @return UnchangedWrite The real conditional write, with the native locking of the server on. */
	private function checkedWrites(): UnchangedWrite {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(true);
		return new UnchangedWrite(new PreWriteCheck(), $config, $this->createMock(ILockingProvider::class));
	}

	/**
	 * @param callable():array<string,mixed> $run Actual effect expected to fail while forming its receipt.
	 * @return ToolFailure Client-safe error from the real failure mapper.
	 */
	private function failure(callable $run): ToolFailure {
		try {
			$run();
		} catch (ToolFailure $error) {
			return $error;
		}
		self::fail('An unreadable receipt must not report success');
	}

	/**
	 * The file is untouched, but the copy stays: the refusal keeps its words and is marked, unless copies are suspended.
	 * @param string $operation Native effect path.
	 * @return void
	 */
	#[DataProvider('operations')]
	public function testARefusalAfterTheCopyIsMarked(string $operation): void {
		$refusals = [
			CommonMessages::conflict() => new ToolFailure(CommonMessages::conflict()),
			CommonMessages::locked() => new LockedException('/private/storage'),
		];
		foreach ($refusals as $message => $refusal) {
			foreach ([false, true] as $suspended) {
				$this->copied = null;
				[$run, $backup] = $this->operation($operation, 'getOwner', new RuntimeException('unused'), $suspended, expectWrite: false);
				$backup->method('assertWritablePath')->willThrowException($refusal);
				$failure = $this->failure($run);
				$copy = $suspended ? '' : self::COPY;
				self::assertSame($refusal instanceof LockedException ? EditingMessages::writeFailed($copy) : $message . ' ' . EditingMessages::originalKept($copy), $failure->getMessage());
				self::assertSame($suspended ? WriteOutcome::Nothing : WriteOutcome::Incomplete, (new WriteOutcomeReader())->failure($failure));
				self::assertSame(0, $this->writes);
			}
		}
	}
}
