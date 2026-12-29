<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use Closure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\ImportMessages;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;

/**
 * The approved bytes, where the import of Tables takes a file it was sent: the folder "import" of its own app data, which no
 * user reaches. Tables never opens the file of the user again, so nothing that happens to it after the plan can enter. A copy
 * goes when its import ends, at the end of the request when that did not work or the request broke off, and with the next
 * import or {@see \OCA\Mcp\BackgroundJob\ImportCopyJob} when the whole process was killed.
 */
final class ImportCopy {
	/** Folder of ImportService::getImportAppDataDir(). */
	private const FOLDER = 'import';
	/** Start of the names of these copies; the ones of Tables start with "import_". */
	private const PREFIX = 'mcp_';
	/** Seconds after which a copy belongs to a request that died; a running import takes less than a minute. */
	private const STALE = 3_600;

	/** @var array<string, ISimpleFolder> copies of this request that are still there, by name */
	private array $pending = [];
	/** The end of the request looks after the pending copies. */
	private bool $watched = false;

	/** @param IAppDataFactory $data app data of the server */
	public function __construct(private IAppDataFactory $data) {
	}

	/**
	 * @template T
	 * @param int $tableId table that gets the rows
	 * @param string $extension extension of the file, which chooses the reader
	 * @param string $content approved bytes
	 * @param Closure(string): T $work what uses the copy, by its name
	 * @return T its answer; the copy is gone by then
	 * @throws ToolFailure when the copy cannot be made; the work did not run
	 */
	public function with(int $tableId, string $extension, string $content, Closure $work): mixed {
		$name = self::PREFIX . $tableId . '_' . bin2hex(random_bytes(16)) . '.' . $extension;
		try {
			$folder = $this->folder();
			$this->removeStale($folder);
			$this->watch($name, $folder);
			$folder->newFile($name)->putContent($content);
			if (!hash_equals(hash('sha256', $content), hash('sha256', $folder->getFile($name)->getContent()))) {
				throw new \UnexpectedValueException('The copy of the file to import differs from the approved one.');
			}
		} catch (\Throwable $failure) {
			$this->discard($name);
			throw new ToolFailure(ImportMessages::notStarted(), 0, $failure);
		}
		try {
			return $work($name);
		} finally {
			$this->discard($name);
		}
	}

	/** @return void removes every copy of this app that a killed process left behind; without the folder there is none */
	public function sweep(): void {
		try {
			$folder = $this->data->get(TablesServices::APP_ID)->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			return;
		}
		$this->removeStale($folder);
	}

	/** @return void the end of the request, also one that ran out of memory or time: removes the copies it still has */
	public function finish(): void {
		foreach (array_keys($this->pending) as $name) {
			$this->discard($name);
		}
	}

	/** @param string $name copy about to be made @param ISimpleFolder $folder its folder @return void makes sure that it goes with this request */
	private function watch(string $name, ISimpleFolder $folder): void {
		$this->pending[$name] = $folder;
		if (!$this->watched) {
			register_shutdown_function($this->finish(...));
			$this->watched = true;
		}
	}

	/** @return ISimpleFolder where Tables looks for a file it was sent */
	private function folder(): ISimpleFolder {
		$data = $this->data->get(TablesServices::APP_ID);
		try {
			return $data->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			return $data->newFolder(self::FOLDER);
		}
	}

	/** @param ISimpleFolder $folder folder of the copies @return void removes the ones of this app that a request which died left behind; one that cannot be removed does not keep the others */
	private function removeStale(ISimpleFolder $folder): void {
		foreach ($folder->getDirectoryListing() as $file) {
			try {
				if (str_starts_with($file->getName(), self::PREFIX) && $file->getMTime() < time() - self::STALE) {
					$file->delete();
				}
			} catch (\Throwable) {
				// Another request removed it, or the next sweep does.
			}
		}
	}

	/** @param string $name copy @return void removes it; one that stays must not hide the result and is tried again when the request ends */
	private function discard(string $name): void {
		$folder = $this->pending[$name] ?? null;
		try {
			$folder?->getFile($name)->delete();
		} catch (NotFoundException) {
			// Already gone, or never made.
		} catch (\Throwable) {
			return;
		}
		unset($this->pending[$name]);
	}
}
