<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Tables\Presentation\ImportMessages;
use OCP\EventDispatcher\{Event, IEventDispatcher};

/**
 * The one call that imports a file: ImportService::importV2(), which the screen of Tables calls for a sheet of this size.
 * ImportService::import() is marked as deprecated, and scheduleImport() would leave the result to a later job that this
 * conversation cannot see. The service adds up its counters over every import it runs, so each import gets its own. It would
 * open a file of the user by its path once more; a file it was sent is the approved one. Tables only answers with numbers, but
 * it tells the other apps about each row right after it stored it, in the same process. Another app may add a row of its own
 * while it is told, and that row is announced the same way: {@see \OCA\Mcp\Modules\Tables\Importing\ImportReceipt} compares both.
 */
final class SheetImporter {
	/** ImportService::IMPORT_TYPE_APP_FILE: a file sent to Tables, in its own app data. */
	private const SENT_FILE = 'app_file';
	/** Sent by RowService::create() as soon as the row is stored. */
	private const ROW_ADDED = 'OCA\\Tables\\Event\\RowAddedEvent';

	/** @param SchemaServices $services native services, checked for the caller @param IEventDispatcher $events tells which rows Tables stored */
	public function __construct(private SchemaServices $services, private IEventDispatcher $events) {
	}

	/**
	 * @param int $tableId table that gets the rows
	 * @param int $newest id of its newest row before
	 * @param string $copy file made by {@see ImportCopy}, by its name
	 * @param array<int, array<string, mixed>> $config where each column of the file goes
	 * @param string $userId authenticated user UID
	 * @param \Closure(): void $starting last checks, right before the call and once Tables is there to take it; a refusal or a new plan of theirs is the answer
	 * @return array{inserted:int, updated:int, createdColumns:int, matchedColumns:int, unread:int, errors:int, rows:list<int>} what Tables counted, and the ids of the new rows the table was told to have meanwhile
	 * @throws ToolFailure|PlanChanged when Tables is not available or the last checks say no; nothing was imported
	 * @throws UncertainWriteFailure when the import started and broke off
	 */
	public function import(int $tableId, int $newest, string $copy, array $config, string $userId, \Closure $starting): array {
		$rows = [];
		$stored = static function (Event $event) use (&$rows, $tableId, $newest): void {
			$row = $event->getRow();
			if ($row->tableId === $tableId && $row->rowId > $newest) {
				$rows[] = $row->rowId;
			}
		};
		try {
			$service = $this->services->get('import', $userId);
			$starting();
		} catch (ToolFailure|PlanChanged $answer) {
			throw $answer;
		} catch (\Throwable $failure) {
			throw new ToolFailure(ImportMessages::notStarted(), 0, $failure);
		}
		// First of all listeners: one that fails must not hide a row that is there.
		$this->events->addListener(self::ROW_ADDED, $stored, PHP_INT_MAX);
		try {
			$counts = $service->importV2($userId, self::SENT_FILE, $copy, $tableId, null, false, $config);
			return ['inserted' => (int)$counts->insertedRowsCount, 'updated' => (int)$counts->updatedRowsCount, 'createdColumns' => (int)$counts->createdColumnsCount,
				'matchedColumns' => (int)$counts->matchingColumnsCount, 'unread' => (int)$counts->errorsParsingCount, 'errors' => (int)$counts->errorsCount, 'rows' => $rows];
		} catch (\Throwable $failure) {
			throw new UncertainWriteFailure(ImportMessages::uncertain(), 0, $failure);
		} finally {
			$this->events->removeListener(self::ROW_ADDED, $stored);
		}
	}
}
