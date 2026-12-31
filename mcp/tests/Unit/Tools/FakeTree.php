<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools;

use OCA\Mcp\Modules\Files\Creation\ExclusiveFileCreation;
use OCA\Mcp\Modules\Files\Creation\NativeFileHooks;
use OCA\Mcp\Modules\Files\Writing\PreWriteCheck;
use OCA\Mcp\Modules\Files\Writing\UnchangedWrite;
use OCA\Mcp\Modules\Files\Writing\UncopiedOverwrite;
use OCA\Mcp\Platform\FileAccess\DestinationWriteCheck;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\IUpdater;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Search\ISearchBinaryOperator;
use OCP\Files\Search\ISearchComparison;
use OCP\Files\Search\ISearchOperator;
use OCP\Files\Search\ISearchOrder;
use OCP\Files\Storage\ILockingStorage;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

/**
 * In-memory file tree whose nodes are PHPUnit mocks of the OCP File/Folder interfaces.
 * Every mutating call is recorded in $ops so tests can prove what was (not) written.
 */
final class FakeTree {
	/** @var array<string, array{type:string, content?:string, mime?:string, id:int, mtime:int, etag:string, readable:bool, updateable:bool, deletable:bool}> */
	public array $nodes = [];
	/** @var list<string> */
	public array $ops = [];
	public array $opened = [];
	/** @var (\Closure(string):void)|null Invoked after a read stream has captured the file contents. */
	public ?\Closure $afterOpen = null;
	/** @var list<string> absolute paths whose getContent() ran, in order */
	public array $contentReads = [];
	/** @var (\Closure(string):void)|null Invoked after getContent() captures the bytes. */
	public ?\Closure $afterContentRead = null;
	/** @var list<string> directory enumerations, including calls made by lock and undo helpers */
	public array $listings = [];
	public ?\Closure $beforeListing = null;
	/** Paths whose copy() must fail, or produce a truncated copy. */
	public array $failCopy = [];
	/** Paths whose move() must fail, as a lock or a permission that changed since the plan. */
	public array $failMove = [];

	/** @var array<string, \Throwable> paths whose move throws this exception, for failures Nextcloud has no typed answer for */
	public array $throwOnMove = [];
	/** @var (\Closure(string, string): void)|null runs after each successful move with its source and target, to change the world between two moves */
	public ?\Closure $afterMove = null;
	/** @var array<string, \Throwable> paths whose copy throws this exception, as files_lock refusing a locked source */
	public array $throwOnCopy = [];
	public array $shortCopy = [];
	/** Display name of the owner returned for every node. */
	public string $ownerName = 'Alice';
	/** Display name of whoever shared a node whose scope is 'shared'. */
	public string $sharedByName = 'Paulo Exemplo';
	/** UID IShare::getSharedBy() answers with; stable33 returns a string, not an IUser. */
	public string $sharedByUid = 'pedro';
	/** Absolute path of the mount a node lives in; null means "the node's own folder". */
	public ?string $mountPath = null;
	public bool $failWrite = false;
	/** When true, FakeTreeStream::stream_write returns 0 to simulate quota stream truncation. */
	public bool $shortWrite = false;
	/** Free space reported by Folder::getFreeSpace(); default is Nextcloud's SPACE_UNLIMITED (-3). */
	public int|float $freeSpace = FileInfo::SPACE_UNLIMITED;
	/** Whether storage() advertises ILockingStorage support. */
	public bool $supportsLocking = true;
	/** Whether the server has filelocking.enabled on, for {@see self::unchangedWrite()}. */
	public bool $fileLocking = true;
	/** Whether putContent() emits the pre-write signal of the server. */
	public bool $writeSignal = true;
	/** In-memory native locking provider used by ExclusiveFileCreation and FakeLockingStorage. */
	public InMemoryLockingProvider $locking;
	/** @var list<object> Events dispatched through the default exclusiveCreation() helper. */
	public array $dispatchedEvents = [];
	/** @var list<string> Filesystem signals ("<signal> <hook path>") emitted through the exclusiveCreation() helper. */
	public array $hookSignals = [];
	/** @var (\Closure(string, string): bool)|null answers true to veto a pre-signal (signal, hook path) through its run flag */
	public ?\Closure $hookVeto = null;
	/** @var (\Closure(string): void)|null Optional hook invoked by Folder::verifyPath(). */
	public ?\Closure $verifyPath = null;
	/** What putContent() or stream write of a file that is not a backup throws, when a test needs a lock or a full quota instead of a denial. */
	public ?\Throwable $writeFailure = null;
	/**
	 * Runs inside Folder::get() before the node is read back, with its absolute path: a test stands for another client
	 * that changes the node between two reads of the caller.
	 *
	 * @var (\Closure(string): void)|null
	 */
	public ?\Closure $beforeGet = null;
	/** @var (\Closure(string,string): void)|null Runs before native owner/storage metadata reads. */
	public ?\Closure $beforeMetadata = null;
	public bool $failBackupWrite = false;
	/** What putContent() of a backup copy throws, as files_lock refusing a write in a locked backup folder. */
	public ?\Throwable $backupWriteFailure = null;
	public bool $shortBackupWrite = false;
	/**
	 * Runs before the node is created (at lock acquisition / newFile), with its absolute path: a test stands for
	 * another client that creates the same name between the caller's check and its write.
	 *
	 * @var (\Closure(string): void)|null
	 */
	public ?\Closure $beforeCreate = null;
	/** @var (\Closure(string): void)|null Runs after the native mkdir result was reported by the signal. */
	public ?\Closure $afterCreateDirectory = null;
	/** @var (\Closure(string): void)|null Runs before the native pre-signal at the destination. */
	public ?\Closure $beforeDestination = null;
	/**
	 * Runs right after the node appears on storage (inside fopen/newFile), with its absolute path.
	 *
	 * @var (\Closure(string): void)|null
	 */
	public ?\Closure $afterCreate = null;
	/** @var (\Closure(string): void)|null runs after each successful write with the path written */
	public ?\Closure $afterWrite = null;
	/** @var (\Closure(string, mixed): void)|null runs at the start of each write with the path and the data it received */
	public ?\Closure $beforeWrite = null;
	/** @var (\Closure(string): void)|null hook after deleting an empty directory */
	public ?\Closure $afterDelete = null;
	/** @var list<\OCP\Files\Search\ISearchQuery> queries received by Folder::search */
	public array $searches = [];
	/** @var array<string,list<string>> absolute paths carrying a system tag of each name, for the systemtag search field (case-insensitive like the native one) */
	public array $taggedByName = [];
	private int $nextId = 100;

	/** Runs in the `preRename` hook of Node::move, before the View does anything, with the source path. */
	public ?\Closure $beforeRename = null;
	/** Runs between the rename signal and the promotion to the exclusive locks, with the source path. */
	public ?\Closure $beforeExclusive = null;
	/** Whether a folder lists the children of the id it was read with, as Nextcloud does, and not of the path. */
	public bool $staleListings = false;
	/** Mounts whose storage performs the native moves. */
	public FakeMounts $mounts;

	public function __construct(private TestCase $test, public string $root = '/alice/files') {
		\OC_Hook::clear();
		$this->locking = new InMemoryLockingProvider();
		$this->mounts = new FakeMounts($test, fn (string $path): string => isset($this->nodes[$path]) ? $this->storageId($path) : $this->storageId(dirname($path)),
			function (string $from, string $to): bool {
				$this->reparent($from, $to);
				return true;
			}, $this->locking);
		\OC\Files\Filesystem::$root = $root;
		$config = $this->mock(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(fn (string $key, bool $default = false): bool => $key === 'filelocking.enabled' ? $this->fileLocking : $default);
		\OC::$server = new class ($config, $this->locking, $this->mounts) {
			private DestinationWriteCheck $destinations;

			public function __construct(private IConfig $config, private ILockingProvider $locking, private FakeMounts $mounts) {
				$this->destinations = new DestinationWriteCheck();
			}

			public function get(string $service): object {
				return match ($service) {
					IConfig::class => $this->config,
					ILockingProvider::class => $this->locking,
					\OCP\Files\Mount\IMountManager::class => $this->mounts->manager(),
					IEventDispatcher::class => $this->mounts->events(),
					\OCP\SystemTag\ISystemTagObjectMapper::class => $this->mounts->tagAssignments(),
					DestinationWriteCheck::class => $this->destinations,
				};
			}
		};
		$this->addFolder($root);
	}

	/** Builds an ExclusiveFileCreation wired to this tree's in-memory locking provider; signals land in $hookSignals. */
	public function exclusiveCreation(?IConfig $config = null, ?IEventDispatcher $events = null, ?ILockingProvider $locking = null): ExclusiveFileCreation {
		if ($config === null) {
			$config = $this->mock(IConfig::class);
			$config->method('getSystemValueBool')->willReturnCallback(static fn (string $key, bool $default = false): bool => $key === 'filelocking.enabled' ? true : $default);
		}
		if ($events === null) {
			$events = $this->mock(IEventDispatcher::class);
			$events->method('dispatchTyped')->willReturnCallback(function (object $event): void {
				$this->dispatchedEvents[] = $event;
			});
		}
		$emit = function (string $signal, array $params): void {
			$this->hookSignals[] = $signal . ' ' . $params['path'];
			if (isset($params['run']) && $this->hookVeto !== null && ($this->hookVeto)($signal, $params['path'])) {
				$params['run'] = false;
			}
		};
		return new ExclusiveFileCreation($locking ?? $this->locking, $config, new NativeFileHooks($events, $emit));
	}

	/** Builds the conditional overwrite over this tree's storages; {@see self::$fileLocking} turns the native locking off. */
	public function unchangedWrite(?ILockingProvider $locking = null): UnchangedWrite {
		$config = $this->mock(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(fn (string $key, bool $default = false): bool => $key === 'filelocking.enabled' ? $this->fileLocking : $default);
		return new UnchangedWrite(new PreWriteCheck(), $config, $locking ?? $this->locking);
	}

	/** Builds the overwrite port of Notes and Collectives over this tree, with the real check. */
	public function contentOverwrite(): UncopiedOverwrite {
		return new UncopiedOverwrite($this->filesystemRoot(), $this->unchangedWrite());
	}

	/** Lock key this tree's storage uses in InMemoryLockingProvider for an absolute node path. */
	public function lockKey(string $absPath, ?string $storageId = null): string {
		$parent = dirname($absPath);
		$sid = $storageId ?? (isset($this->nodes[$absPath]) ? $this->storageId($absPath) : (isset($this->nodes[$parent]) ? $this->storageId($parent) : 'home'));
		return $sid . '::' . ltrim($absPath, '/');
	}

	public function addFolder(string $path, array $flags = []): int {
		$parent = dirname($path);
		if ($parent !== $path && !isset($this->nodes[$parent]) && str_starts_with($path, $this->root . "/")) {
			$this->addFolder($parent);
		}
		$id = $this->nextId++;
		$this->nodes[$path] = ['type' => 'dir', 'id' => $id, 'mtime' => 1759200000, 'etag' => 'e' . $id] + $flags + self::defaults();
		return $id;
	}

	public function addFile(string $path, string $content, string $mime = 'text/plain', array $flags = []): int {
		$parent = dirname($path);
		if (!isset($this->nodes[$parent])) {
			$this->addFolder($parent);
		}
		$id = $this->nextId++;
		$this->nodes[$path] = ['type' => 'file', 'content' => $content, 'mime' => $mime, 'id' => $id, 'mtime' => 1759200000 + $id, 'etag' => 'e' . $id] + $flags + self::defaults();
		return $id;
	}

	public function rootFolder(): Folder {
		return $this->node($this->root);
	}

	public function node(string $path): Node {
		if (!isset($this->nodes[$path])) {
			throw new NotFoundException();
		}
		return $this->nodes[$path]['type'] === 'dir' ? $this->folder($path) : $this->file($path);
	}

	/**
	 * Mirrors Nextcloud's Root above the user folder: id 0, and getParent() throws by design.
	 */
	public function filesystemRoot(): IRootFolder {
		$root = $this->mock(IRootFolder::class);
		$root->method('getId')->willReturn(0);
		$root->method('getName')->willReturn('');
		$root->method('getPath')->willReturn('/');
		$root->method('getUserFolder')->willReturnCallback(fn () => $this->rootFolder());
		$root->method('getParent')->willThrowException(new NotFoundException());
		return $root;
	}

	private static function defaults(): array {
		return ['readable' => true, 'updateable' => true, 'deletable' => true];
	}

	private function mock(string $interface): object {
		return (new \ReflectionMethod($this->test, 'createMock'))->invoke($this->test, $interface);
	}

	private function common(object $mock, string $path): void {
		$mock->method('getPath')->willReturnCallback(fn () => $path);
		$mock->method('getName')->willReturn(basename($path));
		$mock->method('getId')->willReturnCallback(fn () => $this->nodes[$path]['id']);
		$mock->method('getMTime')->willReturnCallback(fn () => $this->nodes[$path]['mtime']);
		$mock->method('getEtag')->willReturnCallback(fn () => $this->nodes[$path]['etag'] ?? '');
		$mock->method('isReadable')->willReturnCallback(fn () => $this->nodes[$path]['readable']);
		$mock->method('isUpdateable')->willReturnCallback(fn () => $this->nodes[$path]['updateable']);
		$mock->method('isDeletable')->willReturnCallback(fn () => $this->nodes[$path]['deletable']);
		$mock->method('getStorage')->willReturnCallback(function () use ($path) {
			($this->beforeMetadata)?->__invoke($path, 'getStorage');
			return $this->storage($path);
		});
		$mock->method('getInternalPath')->willReturn(ltrim($path, '/'));
		$mock->method('getMountPoint')->willReturnCallback(fn () => $this->mount($path));
		$mock->method('getOwner')->willReturnCallback(function () use ($path) {
			($this->beforeMetadata)?->__invoke($path, 'getOwner');
			return $this->owner($path);
		});
		$mock->method('getPermissions')->willReturnCallback(fn () => $this->nodes[$path]['permissions'] ?? \OCP\Constants::PERMISSION_ALL);
		$mock->method('isShareable')->willReturnCallback(fn () => $this->nodes[$path]['shareable'] ?? true);
		$mock->method('isShared')->willReturnCallback(fn () => ($this->nodes[$path]['scope'] ?? 'personal') === 'shared');
		$mock->method('getParent')->willReturnCallback(fn () => $path === $this->root ? $this->filesystemRoot() : $this->node(dirname($path)));
		$mock->method('delete')->willReturnCallback(function () use ($path): void {
			$this->ops[] = "delete $path";
			unset($this->nodes[$path]);
			if ($this->afterDelete !== null) {
				($this->afterDelete)($path);
			}
		});
		$mock->method('move')->willReturnCallback(function (string $target) use ($path): Node {
			$this->ops[] = "move $path $target";
			if (isset($this->throwOnMove[$path])) {
				throw $this->throwOnMove[$path];
			}
			if (in_array($path, $this->failMove, true)) {
				throw new NotPermittedException();
			}
			($this->beforeRename)?->__invoke($path);
			$created = $this->mock(Folder::class);
			$created->method('getPath')->willReturn($target);
			$this->mounts->dispatch('\OCP\Files::preWrite', new \OCP\EventDispatcher\GenericEvent($created));
			$this->viewRename($path, $target);
			if ($this->afterMove !== null) {
				($this->afterMove)($path, $target);
			}
			return $this->node($target);
		});
		$mock->method('copy')->willReturnCallback(function (string $target) use ($path): Node {
			$this->ops[] = "copy $path $target";
			if (isset($this->throwOnCopy[$path])) {
				throw $this->throwOnCopy[$path];
			}
			if (in_array($path, $this->failCopy, true)) {
				throw new NotPermittedException();
			}
			$this->beforeDestinationWrite('copy', $target, $path);
			$this->duplicate($path, $target);
			return $this->node($target);
		});
	}

	/**
	 * The order of View::rename: both paths shared, the signal, both paths exclusive and only then the storage of the
	 * mount. The exclusive lock of the source is held nowhere else.
	 */
	private function viewRename(string $path, string $target): void {
		$held = [];
		$this->mounts->pin($path, $target);
		try {
			foreach ([$path, $target] as $end) {
				$this->mounts->lock('acquireLock', $end, ILockingProvider::LOCK_SHARED);
				$held[] = $end;
			}
			$this->beforeDestinationWrite('rename', $target, $path);
			($this->beforeExclusive)?->__invoke($path);
			$this->mounts->lock('changeLock', $path, ILockingProvider::LOCK_EXCLUSIVE);
			try {
				$this->mounts->lock('changeLock', $target, ILockingProvider::LOCK_EXCLUSIVE);
				$moved = $this->mounts->rename($path, $target);
			} finally {
				foreach ([$path, $target] as $end) {
					$this->mounts->lock('changeLock', $end, ILockingProvider::LOCK_SHARED);
				}
			}
			if (!$moved) {
				throw new NotPermittedException();
			}
		} finally {
			foreach ($held as $end) {
				$this->mounts->lock('releaseLock', $end, ILockingProvider::LOCK_SHARED);
			}
			$this->mounts->pinned = [];
		}
	}

	/** Emits the View's pre-signal immediately before mutating the in-memory namespace. */
	private function beforeDestinationWrite(string $signal, string $target, ?string $source = null): void {
		($this->beforeDestination)?->__invoke($target);
		$run = true;
		$path = substr($target, strlen($this->root));
		$event = $source === null ? ['path' => $path] : ['oldpath' => substr($source, strlen($this->root)), 'newpath' => $path];
		$event['run'] = &$run;
		\OC_Hook::emit('OC_Filesystem', $signal, $event);
		if (!$run) {
			throw new NotPermittedException();
		}
	}

	/**
	 * Nextcloud moves the whole subtree, and the ids of everything under it survive; only the entries move
	 * from one parent to the other.
	 */
	private function reparent(string $path, string $target): void {
		$children = $this->children($path);
		$this->nodes[$target] = $this->nodes[$path];
		unset($this->nodes[$path]);
		foreach ($children as $child) {
			$this->reparent($child, $target . '/' . basename($child));
		}
	}

	/** A copy duplicates the subtree, and every duplicated node gets an id of its own. */
	private function duplicate(string $path, string $target): void {
		$this->nodes[$target] = ['id' => $this->nextId++] + $this->nodes[$path];
		if ($this->nodes[$path]['type'] !== 'dir') {
			if (in_array($path, $this->shortCopy, true)) {
				$this->nodes[$target]['content'] = '';
			}
			return;
		}
		foreach ($this->children($path) as $child) {
			$this->duplicate($child, $target . '/' . basename($child));
		}
	}

	private function file(string $path): File {
		$file = $this->mock(File::class);
		$this->common($file, $path);
		$file->method('getType')->willReturn(FileInfo::TYPE_FILE);
		$file->method('getMimetype')->willReturnCallback(fn () => $this->nodes[$path]['mime']);
		$file->method('getSize')->willReturnCallback(fn () => $this->nodes[$path]['size'] ?? strlen($this->nodes[$path]['content']));
		$file->method('getContent')->willReturnCallback(function () use ($path) {
			$this->contentReads[] = $path;
			$content = $this->nodes[$path]['content'];
			($this->afterContentRead)?->__invoke($path);
			return $content;
		});
		$file->method('fopen')->willReturnCallback(function () use ($path) {
			$this->opened[] = $path;
			$handle = fopen('php://memory', 'w+');
			fwrite($handle, $this->nodes[$path]['content']);
			rewind($handle);
			if ($this->afterOpen !== null) {
				($this->afterOpen)($path);
			}
			return $handle;
		});
		$file->method('putContent')->willReturnCallback(function ($data) use ($path): void {
			$this->ops[] = "write $path";
			if ($this->beforeWrite !== null) {
				($this->beforeWrite)($path, $data);
			}
			// The pre-write signal the View emits under the shared lock; a vetoed write changes nothing.
			$run = true;
			if ($this->writeSignal) {
				\OC_Hook::emit('OC_Filesystem', 'write', ['path' => substr($path, strlen($this->root)), 'run' => &$run]);
			}
			if (!$run) {
				array_pop($this->ops);
				if (is_resource($data)) {
					throw new \OCP\Files\GenericFileException('file_put_contents failed');
				}
				return;
			}
			$isBackup = str_starts_with($path, $this->root . '/MCP backups/');
			if (($isBackup && $this->failBackupWrite) || (!$isBackup && $this->failWrite)) {
				throw new NotPermittedException();
			}
			if ($isBackup && $this->backupWriteFailure !== null) {
				throw $this->backupWriteFailure;
			}
			if (!$isBackup && $this->writeFailure !== null) {
				throw $this->writeFailure;
			}
			$this->nodes[$path]['content'] = is_resource($data) ? stream_get_contents($data) : $data;
			if ($isBackup && $this->shortBackupWrite) {
				$this->nodes[$path]['content'] = '';
			}
			$this->nodes[$path]['etag'] .= '+';
			if ($this->afterWrite !== null) {
				($this->afterWrite)($path);
			}
		});
		return $file;
	}

	private function folder(string $path): Folder {
		$folder = $this->mock(Folder::class);
		$this->common($folder, $path);
		$folder->method('getType')->willReturn(FileInfo::TYPE_FOLDER);
		$folder->method('getMimetype')->willReturn('httpd/unix-directory');
		$folder->method('getSize')->willReturn(0);
		$folder->method('getFreeSpace')->willReturnCallback(fn () => $this->freeSpace);
		$folder->method('verifyPath')->willReturnCallback(function (string $fileName): void {
			if ($this->verifyPath !== null) {
				($this->verifyPath)($fileName);
			}
		});
		$folder->method('lock')->willReturnCallback(function (int $type) use ($path): void {
			if ($path !== $this->root) {
				$this->locking->acquireLock($this->lockKey($path), $type, $path);
			}
		});
		$folder->method('unlock')->willReturnCallback(function (int $type) use ($path): void {
			if ($path !== $this->root) {
				$this->locking->releaseLock($this->lockKey($path), $type);
			}
		});
		// Nextcloud decides isCreatable from the create permission on the node itself.
		$folder->method('isCreatable')->willReturnCallback(fn () => ($this->nodes[$path]['permissions'] ?? \OCP\Constants::PERMISSION_ALL)
			& \OCP\Constants::PERMISSION_CREATE);
		$folder->method('get')->willReturnCallback(function (string $rel) use ($path): Node {
			if ($this->beforeGet !== null) {
				($this->beforeGet)($path . '/' . ltrim($rel, '/'));
			}
			return $this->node(FakePath::below($path, $rel));
		});
		$folder->method('nodeExists')->willReturnCallback(fn (string $rel) => isset($this->nodes[FakePath::below($path, $rel)]));
		$id = $this->nodes[$path]['id'] ?? null;
		$folder->method('getDirectoryListing')->willReturnCallback(function () use ($path, $id): array {
			$this->listings[] = $path;
			($this->beforeListing)?->__invoke($path);
			if ($this->staleListings && ($this->nodes[$path]['id'] ?? null) !== $id) {
				$moved = array_search($id, array_map(static fn (array $node): int => $node['id'], $this->nodes), true);
				return $moved === false ? [] : array_map(fn ($p) => $this->node($p), $this->children($moved));
			}
			return array_map(fn ($p) => $this->node($p), $this->children($path));
		});
		$folder->method('getRelativePath')->willReturnCallback(fn (string $abs) => $abs === $path ? '/' : (str_starts_with($abs, $path . '/') ? substr($abs, strlen($path)) : null));
		$folder->method('newFolder')->willReturnCallback(function (string $name) use ($path): Folder {
			$this->beforeDestinationWrite('write', "$path/$name");
			$this->ops[] = "mkdir $path/$name";
			$this->addFolder("$path/$name");
			\OC_Hook::emit('OC_Filesystem', 'post_write', ['path' => substr("$path/$name", strlen($this->root))]);
			($this->afterCreateDirectory)?->__invoke("$path/$name");
			return $this->folder("$path/$name");
		});
		$folder->method('newFile')->willReturnCallback(function (string $name, $content = null) use ($path): File {
			if ($this->beforeCreate !== null) {
				($this->beforeCreate)("$path/$name");
			}
			$this->beforeDestinationWrite('write', "$path/$name");
			$this->ops[] = "create $path/$name";
			// Like the View, newFile() without content is a touch: a file that is already there keeps its bytes.
			if ($content !== null || !isset($this->nodes["$path/$name"])) {
				$this->addFile("$path/$name", (string)$content, 'text/markdown');
			}
			if ($this->afterCreate !== null) {
				($this->afterCreate)("$path/$name");
			}
			\OC_Hook::emit('OC_Filesystem', 'post_write', ['path' => substr("$path/$name", strlen($this->root))]);
			return $this->file("$path/$name");
		});
		$folder->method('search')->willReturnCallback(function ($query) use ($path): array {
			$this->searches[] = $query;
			$operation = $query->getSearchOperation();

			$evalOp = function ($op, string $p) use (&$evalOp): bool {
				if ($op instanceof ISearchBinaryOperator) {
					$type = $op->getType();
					$args = $op->getArguments();
					if ($type === ISearchBinaryOperator::OPERATOR_AND) {
						foreach ($args as $arg) {
							if (!$evalOp($arg, $p)) {
								return false;
							}
						}
						return true;
					}
					if ($type === ISearchBinaryOperator::OPERATOR_OR) {
						foreach ($args as $arg) {
							if ($evalOp($arg, $p)) {
								return true;
							}
						}
						return false;
					}
					if ($type === ISearchBinaryOperator::OPERATOR_NOT) {
						return !empty($args) && !$evalOp($args[0], $p);
					}
				}
				if ($op instanceof ISearchComparison && $op->getField() === 'systemtag') {
					foreach ($this->taggedByName as $name => $paths) {
						if (strcasecmp($name, (string)$op->getValue()) === 0 && in_array($p, $paths, true)) {
							return true;
						}
					}
					return false;
				}
				if ($op instanceof ISearchComparison) {
					$field = $op->getField();
					$type = $op->getType();
					$targetVal = $op->getValue();
					$nodeVal = match ($field) {
						'mimetype' => $this->nodes[$p]['mime'] ?? 'httpd/unix-directory',
						'name' => basename($p),
						'mtime' => $this->nodes[$p]['mtime'] ?? 0,
						'fileid' => $this->nodes[$p]['id'],
						default => null,
					};
					if ($type === ISearchComparison::COMPARE_LIKE) {
						$regex = '/^' . preg_replace_callback('/\\\\(.)|%|_|[^%_\\\\]+/', static fn ($m) => match (true) {
							isset($m[1]) => preg_quote($m[1], '/'),
							$m[0] === '%' => '.*',
							$m[0] === '_' => '.',
							default => preg_quote($m[0], '/'),
						}, (string)$targetVal) . '$/iu';
						return preg_match($regex, (string)$nodeVal) === 1;
					}
					if ($type === ISearchComparison::COMPARE_GREATER_THAN_EQUAL) {
						return (int)$nodeVal >= (int)$targetVal;
					}
					if ($type === ISearchComparison::COMPARE_LESS_THAN_EQUAL) {
						return (int)$nodeVal <= (int)$targetVal;
					}
					if ($type === ISearchComparison::COMPARE_GREATER_THAN) {
						return (int)$nodeVal > (int)$targetVal;
					}
					if ($type === ISearchComparison::COMPARE_LESS_THAN) {
						return (int)$nodeVal < (int)$targetVal;
					}
					if ($type === ISearchComparison::COMPARE_EQUAL) {
						return (string)$nodeVal === (string)$targetVal;
					}
				}
				return false;
			};

			$matches = array_filter(array_keys($this->nodes), function ($p) use ($path, $operation, $evalOp): bool {
				if (!str_starts_with($p, $path . '/')) {
					return false;
				}
				return $evalOp($operation, $p);
			});

			$orders = method_exists($query, 'getOrder') ? $query->getOrder() : [];
			if (!empty($orders)) {
				usort($matches, function (string $p1, string $p2) use ($orders): int {
					foreach ($orders as $order) {
						$field = $order->getField();
						$dir = $order->getDirection();
						$v1 = match ($field) {
							'mtime' => $this->nodes[$p1]['mtime'] ?? 0,
							'name' => basename($p1),
							'fileid' => $this->nodes[$p1]['id'],
							default => 0,
						};
						$v2 = match ($field) {
							'mtime' => $this->nodes[$p2]['mtime'] ?? 0,
							'name' => basename($p2),
							'fileid' => $this->nodes[$p2]['id'],
							default => 0,
						};
						if ($v1 !== $v2) {
							$cmp = $v1 <=> $v2;
							return $dir === ISearchOrder::DIRECTION_DESCENDING ? -$cmp : $cmp;
						}
					}
					return 0;
				});
			}

			$offset = method_exists($query, 'getOffset') ? (int)$query->getOffset() : 0;
			return array_slice(array_values(array_map(fn ($p) => $this->node($p), $matches)), $offset, $query->getLimit());
		});
		$folder->method('getById')->willReturnCallback(fn (int $id) => array_values(array_map(fn ($p) => $this->node($p),
			array_filter(array_keys($this->nodes), fn ($p) => str_starts_with($p, $path . '/') && $this->nodes[$p]['id'] === $id))));
		$folder->method('getFirstNodeById')->willReturnCallback(function (int $id) use ($path): ?Node {
			foreach (array_keys($this->nodes) as $p) {
				if (str_starts_with($p, $path . '/') && $this->nodes[$p]['id'] === $id) {
					return $this->node($p);
				}
			}
			return null;
		});
		return $folder;
	}

	/**
	 * The storage a node sits on. Supports native ILockingStorage, fopen('w'), cache and updater alongside trash,
	 * shared and home storage checks.
	 */
	private function storage(string $path): object {
		$scope = $this->nodes[$path]['scope'] ?? 'personal';
		$sid = $this->storageId($path);
		$storage = $this->mock($this->supportsLocking ? FakeLockingStorage::class : FakeWrappedShareStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(function (string $class) use ($path, $scope): bool {
			if ($class === ILockingStorage::class) {
				return $this->supportsLocking;
			}
			if ($class === 'OCA\Files_Trashbin\Storage') {
				return $this->nodes[$path]['trash'] ?? true;
			}
			if ($class === \OCP\Files\Storage\ISharedStorage::class) {
				return $scope === 'shared';
			}
			return $class === \OCP\Files\IHomeStorage::class && $scope === 'personal';
		});
		$storage->method('getShare')->willReturnCallback(fn () => $this->shareOf($path));
		$storage->method('getId')->willReturn($sid);
		$storage->method('free_space')->willReturnCallback(fn (): int|float => $this->freeSpace);
		$storage->method('is_dir')->willReturnCallback(fn (string $internal): bool => ($this->nodes['/' . ltrim($internal, '/')]['type'] ?? null) === 'dir');
		$storage->method('file_exists')->willReturnCallback(fn (string $internal): bool => isset($this->nodes['/' . ltrim($internal, '/')]));
		$storage->method('fopen')->willReturnCallback(fn (string $internal, string $mode) => FakeTreeStream::open($this, '/' . ltrim($internal, '/')));
		$updater = $this->mock(IUpdater::class);
		$storage->method('getUpdater')->willReturn($updater);
		$cache = $this->mock(ICache::class);
		$cache->method('getId')->willReturnCallback(fn ($internal): int => (int)($this->nodes['/' . ltrim((string)$internal, '/')]['id'] ?? -1));
		$storage->method('getCache')->willReturn($cache);
		if ($this->supportsLocking) {
			$storage->method('acquireLock')->willReturnCallback(function (string $internal, int $type, ILockingProvider $provider) use ($sid): void {
				$abs = '/' . ltrim($internal, '/');
				if ($type === ILockingProvider::LOCK_SHARED && $this->beforeCreate !== null) {
					($this->beforeCreate)($abs);
				}
				$provider->acquireLock($sid . '::' . ltrim($internal, '/'), $type, $abs);
			});
			$storage->method('changeLock')->willReturnCallback(function (string $internal, int $type, ILockingProvider $provider) use ($sid): void {
				$provider->changeLock($sid . '::' . ltrim($internal, '/'), $type);
			});
			$storage->method('releaseLock')->willReturnCallback(function (string $internal, int $type, ILockingProvider $provider) use ($sid): void {
				$provider->releaseLock($sid . '::' . ltrim($internal, '/'), $type);
			});
		}
		return $storage;
	}

	/**
	 * The identifier IStorage::getId() reports, so a test can put two nodes on different storages.
	 *
	 * @param string $path node path
	 * @return string the storage id, a single one for the whole tree unless a node says otherwise
	 */
	public function storageId(string $path): string {
		return (string)($this->nodes[$path]['storageId'] ?? 'home');
	}

	/**
	 * IShareManager double that answers with whatever shareOf() says for a node, so the wrapped-storage
	 * path of NodeAccessInfo is exercised the way a real share mount would exercise it.
	 *
	 * @return \OCP\Share\IManager the manager
	 */
	public function shareManager(): \OCP\Share\IManager {
		$manager = $this->mock(\OCP\Share\IManager::class);
		$manager->method('getSharesBy')->willReturnCallback(function (string $uid, int $type, ?Node $path = null): array {
			if ($type !== \OCP\Share\IShare::TYPE_USER || $path === null) {
				return [];
			}
			$share = $this->shareOf($path->getPath());
			return $share === null ? [] : [$share];
		});
		return $manager;
	}

	/**
	 * The share a node belongs to, as IShare::getSharedBy() reports it in stable33: a UID string, and an
	 * explicit null for a share with no sharer at all.
	 *
	 * @param string $path node path
	 * @return \OCP\Share\IShare|null the share, when the node is shared
	 */
	public function shareOf(string $path): ?\OCP\Share\IShare {
		if (($this->nodes[$path]['scope'] ?? 'personal') !== 'shared') {
			return null;
		}
		$share = $this->mock(\OCP\Share\IShare::class);
		$share->method('getSharedBy')->willReturn(array_key_exists('sharedBy', $this->nodes[$path])
			? $this->nodes[$path]['sharedBy']
			: $this->sharedByUid);
		$share->method('getShareOwner')->willReturn($this->sharedByUid);
		$attributes = $this->mock(\OCP\Share\IAttributes::class);
		$attributes->method('getAttribute')->willReturnCallback(fn (string $scope, string $key): ?bool =>
			$scope === 'permissions' && $key === 'download' ? ($this->nodes[$path]['download'] ?? null) : null);
		$share->method('getAttributes')->willReturn($attributes);
		return $share;
	}

	/** The mount point a node lives in: only the three shared mounts carry a mount type. */
	private function mount(string $path): object {
		$scope = $this->nodes[$path]['scope'] ?? 'personal';
		$mount = $this->mock(\OCP\Files\Mount\IMountPoint::class);
		$mount->method('getMountType')->willReturn(match ($scope) {
			'team' => 'group',
			'shared' => 'shared',
			'external' => 'external',
			default => '',
		});
		$mount->method('getMountPoint')->willReturn($this->mountPath ?? dirname($path));
		return $mount;
	}

	/** The owner of a node: the viewer for a personal file, the share owner otherwise. */
	private function owner(string $path): object {
		$scope = $this->nodes[$path]['scope'] ?? 'personal';
		$uid = $scope === 'personal' ? 'alice' : 'pedro';
		$user = $this->mock(\OCP\IUser::class);
		$user->method('getUID')->willReturn($uid);
		$user->method('getDisplayName')->willReturn($scope === 'personal' ? $this->ownerName : $this->sharedByName);
		return $user;
	}

	/** @return list<string> */
	private function children(string $path): array {
		return array_values(array_filter(array_keys($this->nodes), fn ($p) => $p !== $path && dirname($p) === $path));
	}
}
