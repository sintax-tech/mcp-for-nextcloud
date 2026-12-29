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
use OCA\Mcp\Modules\Tables\Integration\{ImportCopy, ImportValues, NodeAudience, RowBatchLock, RowBatchReader, SchemaServices, SheetImporter, SheetReader};
use OCA\Mcp\Modules\Tables\Writing\{RelationWriteGate, RowWriteColumns, RowWriteFlow};
use OCA\Mcp\Platform\FileAccess\{AttachmentFiles, CommonMessages};
use OCA\Mcp\Tests\Unit\InMemoryConfig;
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
	/** Copies of files in the app data of Tables. */
	public readonly MemoryAppData $data;
	/** User preferences, where the imports are counted. */
	public readonly IConfig $config;
	/** @var string|null etag of every file, when the storage does not notice a change */
	public ?string $etag = null;
	/** @var Closure(): void|null runs whenever the metadata of a file is read */
	public ?Closure $onInspect = null;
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
		$runs = new ImportRuns($this->config);
		$plans = new ImportPlan($this, new SheetReader(new TemporaryFiles()), new ImportTargets($session, $columns, $reader, new NodeAudience($services), $runs, $services),
			new RelationWriteGate($app), new ImportValues($app), TablesScene::links($test), $states);
		$factory = $stub(IAppDataFactory::class);
		$factory->method('get')->willReturnCallback(fn (string $appId): MemoryAppData => $appId === 'tables' ? $this->data : throw new \LogicException($appId));
		$this->preview = new ImportFilePreview($plans);
		$this->handler = new ImportFileHandler($plans, $admission, new RowBatchLock($locks), new ImportCopy($factory), $runs, new SheetImporter($services), new ImportReceipt($reader),
			new BatchClock(fn (): float => $this->now, 0));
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
			return ['path' => $path, 'name' => basename($path), 'fileId' => 70, 'etag' => $this->etag ?? md5($content), 'size' => strlen($content), 'mime' => 'text/csv'];
		}, $paths);
	}

	/** {@inheritDoc} */
	public function contents(string $userId, array $snapshots, int $limit): array {
		return array_map(fn (array $snapshot): string => $this->files[$snapshot['path']], $snapshots);
	}
}
