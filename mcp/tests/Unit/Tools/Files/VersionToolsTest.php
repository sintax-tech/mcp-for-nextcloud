<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Tests\Unit\Platform\FileAccess\FakeLock;
use OCA\Mcp\Tests\Unit\Platform\FileAccess\FakeLockManager;
use OCA\Mcp\Platform\FileAccess\LockWriteFailure;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\SharedWriteGuard;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCA\Mcp\Tests\Unit\Tools\FakeUsers;
use OCA\Mcp\Platform\FileAccess\LockAwareWrite;
use OCA\Mcp\Modules\Files\Backups\FileBackup;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Reading\ReadableFile;
use OCA\Mcp\Modules\Files\Integration\ReadVersionHandler;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Presentation\VersionMessages;
use OCA\Mcp\Modules\Files\Integration\VersionRestore;
use OCA\Mcp\Modules\Files\Integration\VersionTools;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\App\IAppManager;
use OCP\Files\Folder;
use OCP\Files\Lock\ILock;
use OCP\IUser;
use OCP\IUserManager;
use OCA\Files_Versions\Versions\FakeVersion;
use OCA\Files_Versions\Versions\FakeVersionManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The three version tools on top of files_versions, which Nextcloud 33 only exposes internally. The
 * container double resolves the real class string, so a rename upstream would fail here too.
 */
final class VersionToolsTest extends TestCase {
	private const FILE = '/alice/files/Documentos/ata.md';
	private const MANAGER = 'OCA\Files_Versions\Versions\IVersionManager';

	private FakeTree $tree;
	private FakeVersionManager $manager;
	private VersionTools $tools;
	private IAppManager $apps;
	private IUserManager $users;
	private IUser $user;
	private FileBackup $backup;
	private ReadVersionHandler $reader;

	protected function setUp(): void {
		require_once __DIR__ . '/Stubs/versions_api.php';
		$this->tree = new FakeTree($this);
		$this->tree->addFile(self::FILE, "# Ata\nolá", 'text/markdown');
		$this->manager = FakeVersionManager::with([
			new FakeVersion(1759200000, 1759200000, 9, 'text/markdown', 'ata.md'),
			new FakeVersion(1759100000, 1759100000, 4, 'text/markdown', 'ata.md'),
		]);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn (string $id) => $id === self::MANAGER ? $this->manager : null);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('alice');
		$this->users = $this->createMock(IUserManager::class);
		$this->users->method('get')->willReturn($this->user);
		$this->apps = $this->createMock(IAppManager::class);
		$this->apps->method('isEnabledForUser')->willReturn(true);
		$temp = $this->createMock(\OCP\ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(fn () => tempnam(sys_get_temp_dir(), 'mcp'));
		$time = $this->createMock(\OCP\AppFramework\Utility\ITimeFactory::class);
		$time->method('getTime')->willReturn(1790000000);
		$config = (new \OCA\Mcp\Tests\Unit\InMemoryConfig())->mock($this);
		$this->backup = new FileBackup($this->apps, $this->users, $time, $config);
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$this->tools = new VersionTools($this->apps, $this->users, $this->backup,
			$access, $container,
			versionRestore: $this->wiredRestore($access, $container, null, null));
		$root = $this->createMock(\OCP\Files\IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn () => $this->tree->rootFolder());
		$extractor = new TextExtractor($temp, new FileReadLimit($config));
		$this->reader = new ReadVersionHandler(new FilesCallContext($root), $this->tools, new ReadableFile(),
			$extractor, new \OCA\Mcp\Modules\Files\Extraction\ToolTextContent($extractor), new \OCA\Mcp\Modules\Files\Images\OcrSupport($this->apps));
	}

	/** A version exposes pure text and separate metadata, keeping valid UTF-8 bytes including a BOM. */
	public function testVersionResponseSeparatesTextAndMetadata(): void {
		$bytes = "\u{FEFF}# old\r\n😀\r\n";
		$this->manager->versions[0]->withContent($bytes);
		$result = $this->reader->handle(['path' => '/Documentos/ata.md', 'version' => '1759200000'], 'alice');
		$this->assertSame([['type' => 'text', 'text' => $bytes]], $result['content']);
		$this->assertSame('1759200000', $result['structuredContent']['version']);
		$this->assertSame($bytes, $result['structuredContent']['text']);
		$this->assertTrue($result['structuredContent']['lossless']);
	}

	/** The same cut and lossless status apply to stored versions as to current files. */
	public function testVersionResponseTruncatesWithoutANoticeAndMarksInvalidUtf8(): void {
		$prefix = str_repeat('a', TextExtractor::MAX_CHARS - 1) . '😀';
		$this->manager->versions[0]->withContent($prefix . 'tail');
		$args = ['path' => '/Documentos/ata.md', 'version' => '1759200000'];
		$result = $this->reader->handle($args, 'alice');
		$this->assertSame([['type' => 'text', 'text' => $prefix]], $result['content']);
		$this->assertTrue($result['structuredContent']['truncated']);
		$this->assertSame(TextExtractor::MAX_CHARS + 4, $result['structuredContent']['total_characters']);
		$this->manager->versions[0]->withContent("Jo\xE3o");
		$result = $this->reader->handle($args, 'alice');
		$this->assertFalse($result['structuredContent']['lossless']);
		$this->assertSame('invalid_utf8', $result['structuredContent']['lossless_reason']);
	}

	private function file(): \OCP\Files\File {
		return $this->tree->node(self::FILE);
	}

	public function testListReturnsEveryVersionNewestFirstWithTheAccessDescription(): void {
		$out = $this->tools->list($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', 50, 'alice');
		$this->assertSame(['path', 'access', 'versions', 'truncated'], array_keys($out));
		$this->assertSame('personal', $out['access']['scope']);
		$this->assertFalse($out['truncated']);
		$this->assertSame(['1759200000', '1759100000'], array_column($out['versions'], 'revision'));
		$this->assertSame(['2025-09-30T02:40:00Z', '2025-09-28T22:53:20Z'], array_column($out['versions'], 'timestamp'));
		$this->assertSame([9, 4], array_column($out['versions'], 'size'));
	}

	public function testListHonoursTheLimitAndSaysItCut(): void {
		$out = $this->tools->list($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', 1, 'alice');
		$this->assertCount(1, $out['versions']);
		$this->assertTrue($out['truncated']);
	}

	public function testVersionsRequireTheAppAndTheUser(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(false);
		$tools = new VersionTools($apps, $this->users, $this->backup,
			new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager()), $this->createMock(ContainerInterface::class));
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(VersionMessages::versionsOff());
		$tools->list($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', 50, 'alice');
	}

	/** The app lookup must receive the IUser, not its uid: isEnabledForUser is not typed in OCP. */
	public function testTheAppLookupReceivesTheUserObject(): void {
		$seen = [];
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturnCallback(function (string $app, $user) use (&$seen): bool {
			$seen[] = $user;
			return true;
		});
		$tools = new VersionTools($apps, $this->users, $this->backup,
			new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager()), $this->createMock(ContainerInterface::class));
		try {
			$tools->list($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', 50, 'alice');
		} catch (ToolFailure) {
			// the container double resolves nothing here; only the app lookup is under test
		}
		$this->assertCount(1, $seen);
		$this->assertSame($this->user, $seen[0]);
	}

	public function testReadExtractsTheStoredVersionText(): void {
		$this->manager->versions[0]->withContent('versão antiga');
		$out = $this->reader->read($this->file(), '/Documentos/ata.md', '1759200000', 'alice');
		$this->assertSame('versão antiga', $out['text']);
		$this->assertSame('1759200000', $out['version']);
		$this->assertFalse($out['truncated']);
		$this->assertSame(14, $out['size']);
		$this->assertContains('read', $this->manager->ops);
	}

	public function testReadOfAnImageVersionWarnsThereIsNoText(): void {
		$this->manager->versions[0]->withContent("\xFF\xD8");
		$this->manager->versions[0] = new FakeVersion(1759200000, 1759200000, 2, 'image/jpeg', 'foto.jpg');
		$this->manager->versions[0]->withContent("\xFF\xD8");
		$out = $this->reader->read($this->file(), '/Documentos/foto.jpg', '1759200000', 'alice');
		$this->assertFalse($out['text_layer']);
		$this->assertFalse($out['ocr_active']);
		$this->assertSame(\OCA\Mcp\Modules\Files\Presentation\ImageMessages::noTextOcrInactive(), $out['notice']);
		$this->assertSame('', $out['text']);
	}

	public function testReadRefusesAnUnknownVersion(): void {
		try {
			$this->reader->read($this->file(), '/Documentos/ata.md', 'nope', 'alice');
			$this->fail('an unknown revision must not resolve');
		} catch (ToolFailure $e) {
			$this->assertSame(VersionMessages::versionMissing('nope'), $e->getMessage());
		}
	}

	public function testReadReportsAVersionThatCannotBeOpened(): void {
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(VersionMessages::versionUnreadable());
		$this->reader->read($this->file(), '/Documentos/ata.md', '1759200000', 'alice');
	}

	public function testReadOfTheListedCurrentVersionReturnsTheFileAndOtherMissingVersionsStayMissing(): void {
		$current = (string)$this->file()->getMTime();
		$this->manager->versions[0] = new FakeVersion($current, (int)$current, 10, 'text/markdown', 'ata.md');
		$this->manager->versions[0]->noStoredFile = true;
		$this->manager->versions[1]->noStoredFile = true;
		$out = $this->reader->read($this->file(), '/Documentos/ata.md', $current, 'alice');
		$this->assertSame("# Ata\nolá", $out['text']);
		$this->assertSame($current, $out['version']);
		$this->expectException(\OCP\Files\NotFoundException::class);
		$this->reader->read($this->file(), '/Documentos/ata.md', '1759100000', 'alice');
	}

	public function testRestoreBacksUpThenWritesTheVersion(): void {
		$this->manager->versions[1]->withContent('versão antiga');
		$out = $this->tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
		$this->assertSame(['path', 'size', 'fileId', 'etag', 'access', 'backup', 'version'], array_keys($out));
		$this->assertSame('1759100000', $out['version']);
		$this->assertStringStartsWith('/MCP backups/Documentos/ata.md.', $out['backup']);
		$this->assertSame('# Ata' . "\n" . 'olá', $this->tree->nodes['/alice/files' . $out['backup']]['content']);
		$this->assertSame(['mkdir /alice/files/MCP backups', 'mkdir /alice/files/MCP backups/Documentos',
			'create /alice/files' . $out['backup'], 'write /alice/files' . $out['backup'], 'write ' . self::FILE], $this->tree->ops);
		$this->assertSame('versão antiga', $this->tree->nodes[self::FILE]['content']);
		$this->assertNotContains('rollback', $this->manager->ops);
	}

	/** @return iterable<string, array{bool}> */
	public static function restoreModes(): iterable {
		yield 'without files_lock' => [false];
		yield 'with files_lock' => [true];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('restoreModes')]
	public function testRestoreHookCannotPublishNewlyHiddenReceipt(bool $locked): void {
		$hidden = false;
		$mapper = $this->createMock(\OCP\SystemTag\ISystemTagObjectMapper::class);
		$mapper->method('getTagIdsForObjects')->willReturnCallback(static function (array $ids) use (&$hidden): array {
			return array_fill_keys($ids, $hidden ? ['999'] : []);
		});
		$config = new \OCA\Mcp\Tests\Unit\InMemoryConfig();
		$config->app['mcp'][\OCA\Mcp\Access\Visibility\VisibilityGuard::CONFIG_KEY] = '["999"]';
		$guard = new \OCA\Mcp\Access\ResourceScope\FilesAccessGuard($config->mock($this), $mapper, $this->tree->filesystemRoot());
		$this->assertTrue($guard->isVisible($this->file()));
		$this->tree->afterWrite = static function (string $path) use (&$hidden): void {
			if ($path === self::FILE) { $hidden = true; }
		};
		$this->manager->versions[1]->withContent('old');
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($this->manager);
		$locks = $locked ? (new FakeLockManager())->service($this) : null;
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$tools = new VersionTools($this->apps, $this->users, $this->backup,
			$access, $container, $locks, $guard,
			$this->wiredRestore($access, $container, $locks, $guard));
		try {
			$tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('Restore published a hidden receipt');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}
		$this->assertFalse($guard->isVisible($this->file()));
	}

	/**
	 * @param bool $locked whether files_lock is there
	 * @return array{0: VersionTools, 1: FilesAccessGuard, 2: \Closure(): void} tools behind a real guard, and the switch that tags the file as excluded
	 */
	private function guardedTools(bool $locked): array {
		$hidden = false;
		$mapper = $this->createMock(\OCP\SystemTag\ISystemTagObjectMapper::class);
		$mapper->method('getTagIdsForObjects')->willReturnCallback(static function (array $ids) use (&$hidden): array {
			return array_fill_keys($ids, $hidden ? ['999'] : []);
		});
		$config = new \OCA\Mcp\Tests\Unit\InMemoryConfig();
		$config->app['mcp'][\OCA\Mcp\Access\Visibility\VisibilityGuard::CONFIG_KEY] = '["999"]';
		$guard = new FilesAccessGuard($config->mock($this), $mapper, $this->tree->filesystemRoot());
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($this->manager);
		$locks = $locked ? (new FakeLockManager())->service($this) : null;
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$tools = new VersionTools($this->apps, $this->users, $this->backup, $access, $container, $locks, $guard,
			$this->wiredRestore($access, $container, $locks, $guard));
		return [$tools, $guard, static function () use (&$hidden): void { $hidden = true; }];
	}

	/**
	 * An exclusion tag applied while the backup was written hides the file before anything is restored. The answer is
	 * the plain visibility refusal a file hidden from the start gets: the copy mirrors a hidden file, so it is not named.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('restoreModes')]
	public function testAFileExcludedDuringTheBackupGetsOnlyTheVisibilityRefusal(bool $locked): void {
		[$tools, $guard, $hide] = $this->guardedTools($locked);
		$this->manager->versions[1]->withContent('old');
		$this->tree->afterWrite = static function (string $path) use ($hide): void {
			if (str_contains($path, '/MCP backups/')) { $hide(); }
		};
		try {
			$tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('A file excluded during the backup was restored');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}
		$this->assertNotContains('rollback', $this->manager->ops);
		$this->assertNotContains('write ' . self::FILE, $this->tree->ops);
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
	}

	/**
	 * Nextcloud took the read permission away in a hook of the write. The version is in place, the file stays visible to
	 * the policy, and the refusal of the re-read ends with where the original is kept instead of leaving the copy unannounced.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('restoreModes')]
	public function testAReadPermissionLostDuringTheRestoreStillNamesTheCopy(bool $locked): void {
		[$tools] = $this->guardedTools($locked);
		$this->manager->versions[1]->withContent('old');
		$revoke = function (): void { $this->tree->nodes[self::FILE]['readable'] = false; };
		$this->tree->afterWrite = static function (string $path) use ($revoke): void {
			if ($path === self::FILE) { $revoke(); }
		};
		try {
			$tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('A restore whose file can no longer be read reported a receipt');
		} catch (ToolFailure $e) {
			$this->assertMatchesRegularExpression('#^' . preg_quote(CommonMessages::forbidden(), '#') . ' The original is kept in /MCP backups/Documentos/ata\.md\.[0-9-]+\.bak\.$#', $e->getMessage());
		}
	}

	/** The file is excluded while the version is written and the write then fails: no path of the hidden file or of its copy. */
	#[\PHPUnit\Framework\Attributes\DataProvider('restoreModes')]
	public function testARestoreThatFailsOnceTheFileIsHiddenDoesNotNameTheCopy(bool $locked): void {
		[$tools, , $hide] = $this->guardedTools($locked);
		$this->manager->versions[1]->withContent('old');
		$this->tree->writeFailure = new \RuntimeException('storage failed');
		$this->tree->beforeWrite = static function (string $path) use ($hide): void {
			if ($path === self::FILE) { $hide(); }
		};
		try {
			$tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('A failed restore reported a receipt');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::notFound(), $e->getMessage());
		}
	}

	/** The version is in place, but Nextcloud cannot describe the file for the receipt: the refusal still names the copy. */
	#[\PHPUnit\Framework\Attributes\DataProvider('restoreModes')]
	public function testReceiptMetadataThatCannotBeReadStillNamesTheCopy(bool $locked): void {
		$access = $this->createMock(NodeAccessInfo::class);
		$access->method('describe')->willThrowException(new \OCP\Files\NotFoundException('gone'));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($this->manager);
		$locks = $locked ? (new FakeLockManager())->service($this) : null;
		$this->manager->versions[1]->withContent('old');
		$tools = new VersionTools($this->apps, $this->users, $this->backup, $access, $container, $locks,
			versionRestore: $this->wiredRestore($access, $container, $locks, null));
		try {
			$tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('A restore without its receipt metadata reported success');
		} catch (ToolFailure $e) {
			$this->assertMatchesRegularExpression('#^' . preg_quote(CommonMessages::notFound(), '#') . ' The original is kept in /MCP backups/Documentos/ata\.md\.[0-9-]+\.bak\.$#', $e->getMessage());
		}
	}

	public function testRestoreReportsAVersionThatCannotBeOpened(): void {
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessageMatches('#^' . preg_quote(VersionMessages::versionRestoreFailed(), '#') . ' The original is kept in /MCP backups/Documentos/ata\.md\.[0-9-]+\.bak\.$#');
		$this->tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
	}

	public function testRestoreWithoutVersioningNeverWrites(): void {
		$this->apps = $this->createMock(IAppManager::class);
		$this->apps->method('isEnabledForUser')->willReturn(false);
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$container = $this->createMock(ContainerInterface::class);
		$tools = new VersionTools($this->apps, $this->users, $this->backup,
			$access, $container,
			versionRestore: $this->wiredRestore($access, $container, null, null, $this->apps));
		try {
			$tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('a restore without versioning must not proceed');
		} catch (ToolFailure) {
		}
		$this->assertSame([], $this->manager->ops);
	}

	public function testRestoreRefusesAFileNextcloudWillNotUpdate(): void {
		$this->tree->nodes[self::FILE]['updateable'] = false;
		try {
			$this->tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('a file Nextcloud will not update was restored');
		} catch (ToolFailure $e) {
			$this->assertSame(CommonMessages::forbidden(), $e->getMessage());
		}
		$this->assertNotContains('rollback', $this->manager->ops, 'a recusa vem antes de a versão sobrescrever o arquivo');
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
	}

	/** @return VersionTools the tools with files_lock behind them, holding the given locks */
	private function lockedTools(FakeLockManager $locks): VersionTools {
		$config = (new \OCA\Mcp\Tests\Unit\InMemoryConfig())->mock($this);
		$time = $this->createMock(\OCP\AppFramework\Utility\ITimeFactory::class);
		$time->method('getTime')->willReturn(1790000000);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn (string $id) => $id === self::MANAGER ? $this->manager : null);
		$service = $locks->service($this);
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		return new VersionTools($this->apps, $this->users,
			new FileBackup($this->apps, $this->users, $time, $config, null, $service),
			$access, $container, $service,
			versionRestore: $this->wiredRestore($access, $container, $service, null));
	}

	/**
	 * The restore collaborator over the same apps, container, locks and visibility the tools object uses.
	 *
	 * An absent policy key is mode off, so these tests keep the behaviour they had before the type gate.
	 */
	private function wiredRestore(NodeAccessInfo $access, ContainerInterface $container, ?LockAwareWrite $locks, ?FilesAccessGuard $guard, ?IAppManager $apps = null): VersionRestore {
		return new VersionRestore($apps ?? $this->apps, $this->users, AbsentFileTypePolicy::gate($this), $access, $container, $this->tree->unchangedWrite(), $locks, $guard);
	}

	/**
	 * What VersionManager::rollback() does in Nextcloud 32 to 35 (handleAppLocks): the write refused by a lock of
	 * Text or Office is caught and repeated inside that app's lock scope, where files_lock lets it through. The
	 * double reproduces it: the first try meets the lock, the retry overwrites the file anyway.
	 */
	private function rollbackRetriesInsideTheEditorScope(): void {
		$this->manager->onRollback = function (): void {
			try {
				throw new \OCP\Lock\ManuallyLockedException('/alice/files/Documentos/ata.md', null, 'files_lock/t', 'text', -1);
			} catch (\OCP\Lock\ManuallyLockedException) {
				$this->tree->ops[] = 'rollback in text scope';
				$this->tree->nodes[self::FILE]['content'] = 'versão antiga';
			}
		};
		$this->manager->versions[1]->withContent('versão antiga');
	}

	public function testARestoreOfAFileOpenInAnEditorIsRefusedBeforeTheBackupAndTheRollback(): void {
		$locks = new FakeLockManager();
		$locks->put(new FakeLock($this->tree->nodes[self::FILE]['id'], ILock::TYPE_APP, 'text'));
		$this->rollbackRetriesInsideTheEditorScope();
		try {
			$this->lockedTools($locks)->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('the restore of a locked file went on');
		} catch (LockWriteFailure $e) {
			$this->assertStringStartsWith('The file “/Documentos/ata.md” is locked by Text, usually because it is open there.', $e->getMessage());
		}
		$this->assertNotContains('rollback', $this->manager->ops);
		$this->assertSame([], $this->tree->ops);
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
		$this->assertSame([], $locks->forbidden);
	}

	/**
	 * The lock of the editor appears after the check, so only the storage sees it. The core's rollback would retry in
	 * the editor's scope and overwrite the open document; the restore writes the version through the file instead,
	 * which files_lock refuses, and the core rollback is never called.
	 */
	public function testALockThatAppearsAfterTheCheckIsNeverWrittenOverByTheCoreRetry(): void {
		$locks = new FakeLockManager();
		$this->rollbackRetriesInsideTheEditorScope();
		$this->tree->writeFailure = new \OCP\Lock\ManuallyLockedException('/alice/files/Documentos/ata.md', null, 'files_lock/t', 'text', -1);
		try {
			$this->lockedTools($locks)->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('the restore under the editor lock was reported as a success');
		} catch (UncertainWriteFailure $e) {
			$this->assertInstanceOf(LockWriteFailure::class, $e->getPrevious());
			$this->assertStringContainsString('is locked, and Nextcloud does not say by whom.', $e->getMessage());
			$this->assertMatchesRegularExpression('#The original is kept in /MCP backups/Documentos/ata\.md\.[0-9-]+\.bak\.$#', $e->getMessage());
		}
		$this->assertNotContains('rollback', $this->manager->ops);
		$this->assertNotContains('rollback in text scope', $this->tree->ops);
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
	}

	/** With files_lock there, the version is read through files_versions and written through the file: a new version of the current content comes first, as with any edit. */
	public function testWithALockProviderTheVersionIsWrittenThroughTheFile(): void {
		$this->rollbackRetriesInsideTheEditorScope();
		$out = $this->lockedTools(new FakeLockManager())->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
		$this->assertSame('versão antiga', $this->tree->nodes[self::FILE]['content']);
		$this->assertSame(['list', 'read'], $this->manager->ops);
		$this->assertContains('write ' . self::FILE, $this->tree->ops);
		$this->assertSame("# Ata\nolá", $this->tree->nodes['/alice/files' . $out['backup']]['content']);
		$this->assertSame('1759100000', $out['version']);
	}

	public function testFileReplacedDuringRestoreIsNotIdentifiedInTheReceipt(): void {
		$this->manager->versions[1]->withContent('versão antiga');
		$this->tree->afterWrite = function (string $written): void {
			if ($written === self::FILE) {
				$this->tree->nodes[self::FILE]['id'] += 1000;
			}
		};
		$receipt = $this->lockedTools(new FakeLockManager())->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
		self::assertArrayHasKey('fileId', $receipt);
		self::assertNull($receipt['fileId']);
	}

	/**
	 * The legacy backend lists the current content as a version whose revision is the file's mtime and keeps no
	 * stored file for it. With files_lock there, restoring that listed version must write the current bytes back,
	 * as the core rollback does, and not answer that the resource was not found.
	 */
	public function testTheListedCurrentVersionIsRestoredWithALockProvider(): void {
		$current = (string)$this->file()->getMTime();
		$this->manager->versions[0] = new FakeVersion($current, (int)$current, 10, 'text/markdown', 'ata.md');
		$this->manager->versions[0]->noStoredFile = true;
		$out = $this->lockedTools(new FakeLockManager())->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', $current, 'alice');
		$this->assertSame($current, $out['version']);
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
		$this->assertContains('write ' . self::FILE, $this->tree->ops);
		$this->assertSame("# Ata\nolá", $this->tree->nodes['/alice/files' . $out['backup']]['content']);
	}

	/**
	 * Without a lock provider (Nextcloud 32 and 33 images) the core rollback cannot bring that version back:
	 * Storage::rollback() copies the file to files_versions/<path>.v<mtime> without creating the folders, and fails for
	 * a file whose folder has no stored version yet. That version is written through the file there too.
	 */
	public function testTheListedCurrentVersionIsWrittenThroughTheFileWithoutALockProvider(): void {
		$locks = new FakeLockManager();
		$locks->available = false;
		$current = (string)$this->file()->getMTime();
		$this->manager->versions[0] = new FakeVersion($current, (int)$current, 10, 'text/markdown', 'ata.md');
		$this->manager->versions[0]->noStoredFile = true;
		$out = $this->lockedTools($locks)->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', $current, 'alice');
		$this->assertSame($current, $out['version']);
		$this->assertNotContains('rollback', $this->manager->ops);
		$this->assertContains('write ' . self::FILE, $this->tree->ops);
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
		$this->assertSame("# Ata\nolá", $this->tree->nodes['/alice/files' . $out['backup']]['content']);
	}

	/** The same without LockAwareWrite wired at all: the write goes through the file without a lock check. */
	public function testTheListedCurrentVersionIsWrittenThroughTheFileWithoutLockAwareWrite(): void {
		$current = (string)$this->file()->getMTime();
		$this->manager->versions[0] = new FakeVersion($current, (int)$current, 10, 'text/markdown', 'ata.md');
		$this->manager->versions[0]->noStoredFile = true;
		$out = $this->tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', $current, 'alice');
		$this->assertNotContains('rollback', $this->manager->ops);
		$this->assertContains('write ' . self::FILE, $this->tree->ops);
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
		$this->assertSame("# Ata\nolá", $this->tree->nodes['/alice/files' . $out['backup']]['content']);
	}

	/** An older version whose stored file disappeared after the lookup is still refused, and the refusal names the backup already taken. */
	public function testAStoredVersionGoneAfterTheBackupIsRefusedAndNamesTheCopy(): void {
		$this->manager->versions[1]->noStoredFile = true;
		try {
			$this->lockedTools(new FakeLockManager())->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('a version without its stored file was restored');
		} catch (ToolFailure $e) {
			$this->assertMatchesRegularExpression('#^' . preg_quote(CommonMessages::notFound(), '#') . ' The original is kept in /MCP backups/Documentos/ata\.md\.[0-9-]+\.bak\.$#', $e->getMessage());
		}
		$this->assertNotContains('write ' . self::FILE, $this->tree->ops);
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
	}

	public function testAVersionThatCannotBeReadIsNotRestored(): void {
		try {
			$this->lockedTools(new FakeLockManager())->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('an unreadable version was restored');
		} catch (ToolFailure $e) {
			$this->assertMatchesRegularExpression('#^' . preg_quote(VersionMessages::versionRestoreFailed(), '#') . ' The original is kept in /MCP backups/Documentos/ata\.md\.[0-9-]+\.bak\.$#', $e->getMessage(), 'the backup taken before is announced');
		}
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
	}

	/**
	 * The version file must not be open while the file is written (files_lock cannot raise the lock the write needs
	 * otherwise): the restore copies the version, closes its stream, and writes the copy from its first byte.
	 */
	public function testTheVersionStreamIsClosedBeforeTheFileIsWritten(): void {
		$version = $this->manager->versions[1]->withContent('versão antiga');
		$seen = [];
		$this->tree->beforeWrite = function (string $path, mixed $data) use ($version, &$seen): void {
			if ($path === self::FILE) {
				$seen = ['versionStreamClosed' => !is_resource($version->handles[0]), 'dataIsOtherStream' => is_resource($data)
					&& get_resource_id($data) !== get_resource_id($version->handles[0])];
			}
		};
		$this->lockedTools(new FakeLockManager())->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
		$this->assertSame(['versionStreamClosed' => true, 'dataIsOtherStream' => true], $seen);
		$this->assertSame('versão antiga', $this->tree->nodes[self::FILE]['content'], 'the copy is written from its first byte');
		$this->assertCount(1, $version->handles, 'the version is read once');
	}

	/** A version that cannot be copied is never written over the file, and its stream is closed. */
	public function testAVersionThatCannotBeCopiedLeavesTheFileUntouched(): void {
		$version = $this->manager->versions[1];
		$version->failingRead = true;
		try {
			$this->lockedTools(new FakeLockManager())->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('a version that could not be copied was restored');
		} catch (ToolFailure $e) {
			$this->assertMatchesRegularExpression('#^' . preg_quote(VersionMessages::versionRestoreFailed(), '#') . ' The original is kept in /MCP backups/Documentos/ata\.md\.[0-9-]+\.bak\.$#', $e->getMessage(), 'the backup taken before is announced');
		}
		$this->assertNotContains('write ' . self::FILE, $this->tree->ops, 'nothing was written over the file');
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
		$this->assertFalse(is_resource($version->handles[0]), 'the stream of the version is closed');
	}

	/** A lock that refuses the write still tells where the original is kept, and no stream of the version stays open. */
	public function testALockRefusalStillCarriesTheNoteAndLeavesNoStreamOpen(): void {
		$version = $this->manager->versions[1]->withContent('versão antiga');
		$this->tree->writeFailure = new \OCP\Lock\ManuallyLockedException('/alice/files/Documentos/ata.md', null, 'files_lock/t', 'text', -1);
		try {
			$this->lockedTools(new FakeLockManager())->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('the restore under the lock was reported as a success');
		} catch (UncertainWriteFailure $e) {
			$this->assertInstanceOf(LockWriteFailure::class, $e->getPrevious());
			$this->assertMatchesRegularExpression('#The original is kept in /MCP backups/Documentos/ata\.md\.[0-9-]+\.bak\.$#', $e->getMessage());
		}
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
		$this->assertFalse(is_resource($version->handles[0]));
	}

	public function testTheOwnManualLockLetsTheRestoreThrough(): void {
		$locks = new FakeLockManager();
		$locks->put(new FakeLock($this->tree->nodes[self::FILE]['id'], ILock::TYPE_USER, 'alice'));
		$this->rollbackRetriesInsideTheEditorScope();
		$this->lockedTools($locks)->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
		$this->assertSame('versão antiga', $this->tree->nodes[self::FILE]['content']);
	}

	/** The core rollback cannot compare the file under its lock, so without a lock provider the version goes through the file too. */
	public function testWithoutALockProviderTheVersionIsAlsoWrittenThroughTheFile(): void {
		$locks = new FakeLockManager();
		$locks->available = false;
		$this->rollbackRetriesInsideTheEditorScope();
		$this->lockedTools($locks)->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
		$this->assertSame('versão antiga', $this->tree->nodes[self::FILE]['content']);
		$this->assertSame(['list', 'read'], $this->manager->ops);
	}

	/**
	 * The point of the restore: the backup keeps what the file held before the version overwrote it. A write
	 * that ran first would leave a "backup" of the restored version and lose the current content for good.
	 */
	public function testTheBackupHoldsTheCurrentContentBecauseItIsTakenBeforeTheWrite(): void {
		$this->manager->versions[1]->withContent('versão antiga');
		$out = $this->tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
		$this->assertSame("# Ata\nolá", $this->tree->nodes['/alice/files' . $out['backup']]['content'], 'o conteúdo de antes está no backup');
		$this->assertSame('versão antiga', $this->tree->nodes[self::FILE]['content']);
		$this->assertSame(['write /alice/files' . $out['backup'], 'write ' . self::FILE], array_slice($this->tree->ops, -2), 'o backup antes da versão');
	}

	/** A backup that could not be written stops the restore before the version touches the file. */
	public function testARestoreWhoseBackupFailsNeverWritesTheVersion(): void {
		$this->manager->versions[1]->withContent('versão antiga');
		$this->tree->failBackupWrite = true;
		try {
			$this->tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
			$this->fail('a restore without its backup went on');
		} catch (ToolFailure) {
		}
		$this->assertSame(['list'], $this->manager->ops);
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
	}

	/** The current file's share governs delivery of stored version content. */
	public function testVersionReadChecksTheDownloadAttribute(): void {
		$path = '/Documentos/ata.md';
		$absolute = '/alice/files' . $path;
		$this->tree->nodes[$absolute]['scope'] = 'shared';
		$this->tree->nodes[$absolute]['download'] = false;
		$this->manager->versions[0]->withContent('older revision');

		try {
			$this->reader->handle(['path' => $path, 'version' => '1759200000'], 'alice');
			self::fail('A download-disabled version returned content');
		} catch (ToolFailure $failure) {
			self::assertSame('Downloading the contents of this item is not allowed.', $failure->getMessage());
		}
		self::assertNotContains('read', $this->manager->ops);
		$this->tree->nodes[$absolute]['download'] = true;
		self::assertSame('older revision', $this->reader->handle(['path' => $path, 'version' => '1759200000'], 'alice')['structuredContent']['text']);
	}

	/** @return array<string, array{bool, bool}> whether files_lock is there and whether the ETag tells the change */
	public static function changesDuringTheRestore(): array {
		return ['same ETag' => [false, false], 'new ETag' => [false, true], 'same ETag, files_lock' => [true, false], 'new ETag, files_lock' => [true, true]];
	}

	/**
	 * @param bool $locked whether files_lock is there
	 * @param bool $etag whether the other client's write changed the ETag
	 * @return void another client writes once the copy is there: its bytes stay and the refusal names the copy
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('changesDuringTheRestore')]
	public function testAChangeAfterTheCopyIsAConflictAndIsKept(bool $locked, bool $etag): void {
		$this->manager->versions[1]->withContent('old');
		$this->tree->beforeWrite = function (string $path) use ($etag): void {
			if ($path === self::FILE) {
				$this->tree->nodes[self::FILE]['content'] = "# Ata\nolee";
				$this->tree->nodes[self::FILE]['etag'] .= $etag ? '+' : '';
			}
		};
		$message = $this->refusedRestore($locked ? $this->lockedTools(new FakeLockManager()) : $this->tools);
		self::assertStringStartsWith(CommonMessages::conflict() . ' The original is kept in /MCP backups/Documentos/ata.md.', $message);
		self::assertSame("# Ata\nolee", $this->tree->nodes[self::FILE]['content']);
	}

	/** @return void a change while the copy is made is a conflict too, although the version was already found */
	public function testAChangeDuringTheCopyIsAConflict(): void {
		$this->manager->versions[1]->withContent('old');
		$this->tree->afterWrite = function (string $path): void {
			if (str_contains($path, '/MCP backups/')) {
				$this->tree->nodes[self::FILE]['content'] = "# Ata\nolee";
			}
		};
		self::assertStringStartsWith(CommonMessages::conflict(), $this->refusedRestore($this->tools));
		self::assertSame("# Ata\nolee", $this->tree->nodes[self::FILE]['content']);
	}

	/** @return void without native locking, or for a share without download, nothing is copied and the plan can refuse the same */
	public function testWhatTheWriteCannotCompareIsRefusedBeforeTheCopy(): void {
		$this->manager->versions[1]->withContent('old');
		$this->tree->fileLocking = false;
		self::assertSame(\OCA\Mcp\Modules\Files\Presentation\EditingMessages::lockingUnavailable(), $this->refusedRestore($this->tools));
		$this->tree->fileLocking = true;
		$this->tree->nodes[self::FILE] = ['scope' => 'shared', 'download' => false] + $this->tree->nodes[self::FILE];
		$denied = 'Downloading the contents of this item is not allowed.';
		self::assertSame($denied, $this->refusedRestore($this->tools));
		self::assertSame([], $this->tree->ops);
		$this->expectExceptionMessage($denied);
		$this->tools->assertReplaceable($this->file());
	}

	/** @return void a stream is cut at the free space, so a version that does not fit with its copy is refused before both */
	public function testAVersionThatDoesNotFitIsRefusedBeforeTheCopy(): void {
		$this->manager->versions[1]->withContent('old!');
		$this->tree->freeSpace = strlen("# Ata\nolá") + 3;
		self::assertSame(CommonMessages::insufficientQuota(), $this->refusedRestore($this->tools));
		self::assertSame([], $this->tree->ops);
	}

	/** @return array<string, array{string, int}> what the version holds and the size files_versions announces */
	public static function versionsOfAnotherSize(): array {
		return ['ends early' => ['ol', 4], 'is empty' => ['', 4], 'is longer' => ['older', 4]];
	}

	/**
	 * @param string $content what the version holds
	 * @param int $announced the size files_versions announces
	 * @return void a version that is not the size announced is refused before the file is touched
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('versionsOfAnotherSize')]
	public function testAVersionOfAnotherSizeThanAnnouncedIsNeverWritten(string $content, int $announced): void {
		$this->manager->versions[1]->withContent($content, $announced);
		self::assertStringStartsWith(VersionMessages::versionRestoreFailed() . ' The original is kept in ', $this->refusedRestore($this->tools));
		self::assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
		self::assertNotContains('write ' . self::FILE, $this->tree->ops);
	}

	/** @return array<string, array{string}> what the file holds after a write that ended without an error */
	public static function filesThatAreNotTheVersion(): array {
		return ['cut at the free space' => ['versão'], 'emptied' => [''], 'same size, other bytes' => ['VERSÃO antiga']];
	}

	/**
	 * @param string $left what the file holds after the write
	 * @return void a file that does not hold the version is uncertain, never a restore
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('filesThatAreNotTheVersion')]
	public function testAWriteThatDidNotLeaveTheVersionIsUncertain(string $left): void {
		$this->manager->versions[1]->withContent('versão antiga');
		$this->tree->afterWrite = function (string $path) use ($left): void {
			if ($path === self::FILE) {
				$this->tree->nodes[self::FILE]['content'] = $left;
			}
		};
		$out = $this->tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
		self::assertSame(['uncertain', false, strlen($left)], [$out['outcome'], $out['verified'], $out['size']]);
		self::assertStringContainsString('could not be confirmed', $out['message']);
		self::assertStringContainsString($out['backup'], $out['message']);
		self::assertSame("# Ata\nolá", $this->tree->nodes['/alice/files' . $out['backup']]['content']);
	}

	/** @return void room taken by someone else while the copy was made refuses the restore before the file is touched */
	public function testRoomLostDuringTheCopyIsRefusedBeforeTheWrite(): void {
		$this->manager->versions[1]->withContent('versão antiga');
		$this->tree->afterWrite = function (string $path): void {
			$this->tree->freeSpace = str_contains($path, '/MCP backups/') ? 1 : $this->tree->freeSpace;
		};
		self::assertStringStartsWith(CommonMessages::insufficientQuota() . ' The original is kept in ', $this->refusedRestore($this->tools));
		self::assertNotContains('write ' . self::FILE, $this->tree->ops);
	}

	/** @return void a server that wrote without asking the check never gives a receipt */
	public function testARestoreWithoutTheCheckIsUnconfirmed(): void {
		$this->manager->versions[1]->withContent('old');
		$this->tree->beforeWrite = function (string $path): void {
			$this->tree->writeSignal = $path !== self::FILE;
		};
		$message = $this->refusedRestore($this->tools);
		self::assertStringContainsString('its current state could not be confirmed', $message);
		self::assertStringContainsString('/MCP backups/Documentos/ata.md.', $message);
	}

	/** @return void a write with the same size and ETag between the read and the copy: the copy holds that write, so it is not announced as the original */
	public function testACopyOfAnotherWriteIsNotAnnouncedAsTheOriginal(): void {
		$this->manager->versions[1]->withContent('old');
		$this->tree->afterOpen = function (string $path): void {
			if ($path === self::FILE) {
				$this->tree->afterOpen = null;
				$this->tree->nodes[self::FILE]['content'] = "# Ata\nolee";
			}
		};
		$message = $this->refusedRestore($this->tools);
		self::assertStringStartsWith(CommonMessages::conflict() . ' The copy in /MCP backups/Documentos/ata.md.', $message);
		self::assertStringContainsString('may not match the original. Check the versions of the file in Nextcloud', $message);
		self::assertStringNotContainsString('The original is kept', $message);
		self::assertSame("# Ata\nolee", $this->tree->nodes[self::FILE]['content']);
	}

	/** @return void a copy that no longer holds the original stops the restore and is not announced as the original */
	public function testAnInvalidCopyStopsTheRestore(): void {
		$this->manager->versions[1]->withContent('old');
		$this->tree->afterWrite = function (string $path): void {
			if (str_contains($path, '/MCP backups/')) {
				$this->tree->beforeWrite = function () use ($path): void {
					$this->tree->nodes[$path]['content'] = 'cut';
				};
			}
		};
		self::assertStringNotContainsString('The original is kept', $this->refusedRestore($this->tools));
		self::assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
	}

	/**
	 * @param VersionTools $tools tools under test
	 * @return string message of the refused restore of the older version
	 */
	private function refusedRestore(VersionTools $tools): string {
		try {
			$tools->restore($this->tree->rootFolder(), $this->file(), '/Documentos/ata.md', '1759100000', 'alice');
		} catch (ToolFailure $e) {
			return $e->getMessage();
		}
		self::fail('The restore went through');
	}
}
