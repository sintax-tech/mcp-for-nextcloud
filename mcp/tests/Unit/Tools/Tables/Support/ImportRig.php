<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Support;

use Closure;
use OCA\Mcp\Access\Grants\RenewedAdmission;
use OCA\Mcp\Mcp\Batch\BatchClock;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Importing\{ImportFileHandler, ImportFilePreview, ImportPlan, ImportReceipt, ImportRuns, ImportTargets};
use OCA\Mcp\Modules\Tables\Integration\{ImportCopy, ImportValues, NodeAudience, RowBatchLock, RowBatchReader, SchemaServices, SheetImporter, SheetMemory, SheetReader};
use OCA\Mcp\Modules\Tables\Writing\{RelationWriteGate, RowWriteColumns, RowWriteFlow};
use OCA\Mcp\Platform\FileAccess\{AttachmentFiles, CommonMessages};
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\EventDispatcher\{Event, IEventDispatcher};
use OCP\Files\AppData\IAppDataFactory;
use OCP\IConfig;
use OCP\Lock\{ILockingProvider, LockedException};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Stubs/tables_spreadsheet.php';

/** The import over {@see FakeTablesWriteApp}, with files in memory and a lock, a policy and a clock a test can move. */
final class ImportRig implements AttachmentFiles {
	/** @var array<string, string> readable files by path; one that is absent is refused as the gates of files_read refuse it */
	public array $files = [];
	/** @var array<string, true> locks held now */
	public array $held = [];
	/** What the MCP policy answers right before the import. */
	public bool $admits = true;
	/** @var list<list<mixed>> what the policy was asked */
	public array $asked = [];
	/** Seconds on the clock of the call. */
	public float $now = 0.0;
	/** The import service of Tables cannot be built. */
	public bool $serviceMissing = false;
	/** @var Closure(): void|null runs once the plan was checked and the copy was made, before the last look at the table */
	public ?Closure $beforeImport = null;
	/** Bytes the process has left. */
	public int $memory = 1 << 30;
	/** @var array<string, list<array{call:callable, priority:int}>> listeners by event, in their order */
	public array $listeners = [];
	/** Copies of files in the app data of Tables. */
	public readonly MemoryAppData $data;
	/** User preferences, where the imports are counted. */
	public readonly IConfig $config;
	/** @var string|null etag of every file, when the storage does not notice a change */
	public ?string $etag = null;
	/** @var Closure(): void|null runs whenever the metadata of a file is read */
	public ?Closure $onInspect = null;
	/** @var array<string, int> ids of files by path, 70 for the others */
	public array $fileIds = [];
	/** @var Closure(): void|null runs once an import was counted in the preferences */
	public ?Closure $onCount = null;
	/** Times the bytes of a file were read. */
	public int $reads = 0;
	public readonly ImportFileHandler $handler;
	public readonly ImportFilePreview $preview;

	/**
	 * @param TestCase $test the running test
	 * @param RowWriteFlow $flow the row writes, whose session guard the import shares
	 * @param FakeTablesWriteApp $app the app
	 * @param PlanState $states plan states
	 */
	public function __construct(TestCase $test, RowWriteFlow $flow, FakeTablesWriteApp $app, PlanState $states) {
		$this->data = new MemoryAppData();
		$this->config = (new InMemoryConfig())->mock($test);
		$app->files = fn (string $name): string => $this->data->getFile($name)->getContent();
		$stub = Closure::bind(static fn (string $type): object => TestCase::createStub($type), null, TestCase::class);
		$part = static fn (object $owner, string $name): object => (fn () => $this->$name)->call($owner);
		$session = $part($part($flow, 'writer'), 'session');
		$services = $stub(SchemaServices::class);
		$services->method('version')->willReturnCallback(static fn (): string => $app->version());
		$services->method('nodeType')->willReturnCallback(static fn (string $type): int => $type === 'view' ? 1 : 0);
		$services->method('get')->willReturnCallback(function (string $name, string $uid) use ($app): object {
			return match ($name) {
				'import' => $this->serviceMissing ? throw new \RuntimeException('no such service') : $app->importer(),
				'viewMapper' => $app->native('OCA\\Tables\\Db\\ViewMapper', $uid),
				'contextMapper' => $app->native('OCA\\Tables\\Db\\ContextMapper', $uid),
				'shares' => $app->native('OCA\\Tables\\Service\\ShareService', $uid),
				'contextNodeMapper' => $app->native('OCA\\Tables\\Db\\ContextNodeRelationMapper', $uid),
			};
		});
		$locks = $stub(ILockingProvider::class);
		$locks->method('acquireLock')->willReturnCallback(function (string $path): void {
			isset($this->held[$path]) ? throw new LockedException($path) : $this->held[$path] = true;
		});
		$locks->method('isLocked')->willReturnCallback(fn (string $path): bool => isset($this->held[$path]));
		$locks->method('releaseLock')->willReturnCallback(function (string $path): void {
			unset($this->held[$path]);
		});
		$admission = $stub(RenewedAdmission::class);
		$admission->method('admits')->willReturnCallback(function (mixed ...$question): bool {
			$this->asked[] = $question;
			if ($this->beforeImport !== null) {
				($this->beforeImport)();
			}
			return $this->admits;
		});
		$reader = new RowBatchReader($app);
		$columns = new RowWriteColumns($app);
		$preferences = $stub(IConfig::class);
		$preferences->method('getUserValue')->willReturnCallback($this->config->getUserValue(...));
		$preferences->method('setUserValue')->willReturnCallback(function (string $uid, string $appId, string $key, string $value): void {
			$this->config->setUserValue($uid, $appId, $key, $value);
			if ($this->onCount !== null) {
				($this->onCount)();
			}
		});
		$runs = new ImportRuns($preferences);
		$plans = new ImportPlan($this, new SheetReader(new TemporaryFiles(), new SheetMemory(1 << 31, fn (): int => (1 << 31) - $this->memory)), new ImportTargets($session, $columns, $reader, new NodeAudience($services), $runs, $services),
			new RelationWriteGate($app), new ImportValues($app), TablesScene::links($test), $states);
		$factory = $stub(IAppDataFactory::class);
		$factory->method('get')->willReturnCallback(fn (string $appId): MemoryAppData => $appId === 'tables' ? $this->data : throw new \LogicException($appId));
		$this->preview = new ImportFilePreview($plans);
		$this->handler = new ImportFileHandler($plans, $admission, new RowBatchLock($locks), new ImportCopy($factory), $runs, new SheetImporter($services, $this->events($app, $stub(IEventDispatcher::class))), new ImportReceipt($reader),
			new BatchClock(fn (): float => $this->now, 0));
	}

	/** @param FakeTablesWriteApp $app the app @param IEventDispatcher&\PHPUnit\Framework\MockObject\Stub $events dispatcher @return IEventDispatcher it, which tells about the rows of the app, the first priority first */
	private function events(FakeTablesWriteApp $app, IEventDispatcher $events): IEventDispatcher {
		$events->method('addListener')->willReturnCallback(function (string $name, callable $listener, int $priority = 0): void {
			$this->listeners[$name][] = ['call' => $listener, 'priority' => $priority];
			usort($this->listeners[$name], static fn (array $one, array $other): int => $other['priority'] <=> $one['priority']);
		});
		$events->method('removeListener')->willReturnCallback(function (string $name, callable $listener): void {
			$this->listeners[$name] = array_values(array_filter($this->listeners[$name], static fn (array $known): bool => $known['call'] !== $listener));
		});
		$app->rowAdded = function (int $tableId, int $id): void {
			$event = new class((object)['tableId' => $tableId, 'rowId' => $id]) extends Event {
				/** @param object $row the row as Tables tells others about it */
				public function __construct(private object $row) {
					parent::__construct();
				}

				/** @return object it */
				public function getRow(): object {
					return $this->row;
				}
			};
			foreach ($this->listeners['OCA\\Tables\\Event\\RowAddedEvent'] ?? [] as $listener) {
				$listener['call']($event);
			}
		};
		return $events;
	}

	/** @param TestCase $test the running test @param FakeTablesWriteApp $app the app @param string $user session user @return self the tool for that user */
	public static function of(TestCase $test, FakeTablesWriteApp $app, string $user = 'alice'): self {
		$flow = TablesWriteWiring::flow($test, $app, $user);
		return new self($test, $flow, $app, (fn () => $this->states)->call((fn () => $this->plans)->call($flow)));
	}

	/** @param list<list<mixed>> $rows cells, the titles first @param array<string, mixed> $more title or size of the sheet @return string an XLSX as {@see Stubs/tables_spreadsheet.php} reads it */
	public static function xlsx(array $rows, array $more = []): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'sheet');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		$zip->addFromString('sheet.json', json_encode($more + ['title' => 'Sheet 1', 'rows' => $rows], JSON_THROW_ON_ERROR));
		$zip->close();
		$content = (string)file_get_contents($path);
		unlink($path);
		return $content;
	}

	/** {@inheritDoc} */
	public function inspect(string $userId, array $paths): array {
		if ($this->onInspect !== null) {
			($this->onInspect)();
		}
		return array_map(function (string $path): array {
			$content = $this->files[$path] ?? throw new ToolFailure(CommonMessages::notFound());
			return ['path' => $path, 'name' => basename($path), 'fileId' => $this->fileIds[$path] ?? 70, 'etag' => $this->etag ?? md5($content), 'size' => strlen($content), 'mime' => 'text/csv'];
		}, $paths);
	}

	/** {@inheritDoc} */
	public function contents(string $userId, array $snapshots, int $limit): array {
		$this->reads++;
		return array_map(fn (array $snapshot): string => $this->files[$snapshot['path']], $snapshots);
	}
}
