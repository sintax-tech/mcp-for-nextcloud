<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Tables\Presentation\ImportMessages;
use OCA\Mcp\Modules\Tables\TablesUnavailableException;

/**
 * The one call that imports a file: ImportService::importV2(), which the screen of Tables calls for a sheet of this size.
 * ImportService::import() is marked as deprecated, and scheduleImport() would leave the result to a later job that this
 * conversation cannot see. The service adds up its counters over every import it runs, so each import gets its own. It would
 * open a file of the user by its path once more; a file it was sent is the approved one.
 */
final class SheetImporter {
	/** ImportService::IMPORT_TYPE_APP_FILE: a file sent to Tables, in its own app data. */
	private const SENT_FILE = 'app_file';

	/** @param SchemaServices $services native services, checked for the caller */
	public function __construct(private SchemaServices $services) {
	}

	/**
	 * @param int $tableId table that gets the rows
	 * @param string $copy file made by {@see ImportCopy}, by its name
	 * @param array<int, array<string, mixed>> $config where each column of the file goes
	 * @param string $userId authenticated user UID
	 * @param \Closure(): void $starting runs right before the call, once Tables is there to take it
	 * @return array{inserted:int, updated:int, createdColumns:int, matchedColumns:int, unread:int, errors:int} what Tables counted
	 * @throws ToolFailure when Tables is not available; nothing was imported
	 * @throws UncertainWriteFailure when the import started and broke off
	 */
	public function import(int $tableId, string $copy, array $config, string $userId, \Closure $starting): array {
		try {
			$service = $this->services->get('import', $userId);
			$starting();
		} catch (TablesUnavailableException $unavailable) {
			throw $unavailable;
		} catch (\Throwable $failure) {
			throw new ToolFailure(ImportMessages::notStarted(), 0, $failure);
		}
		try {
			$counts = $service->importV2($userId, self::SENT_FILE, $copy, $tableId, null, false, $config);
			return ['inserted' => (int)$counts->insertedRowsCount, 'updated' => (int)$counts->updatedRowsCount, 'createdColumns' => (int)$counts->createdColumnsCount,
				'matchedColumns' => (int)$counts->matchingColumnsCount, 'unread' => (int)$counts->errorsParsingCount, 'errors' => (int)$counts->errorsCount];
		} catch (\Throwable $failure) {
			throw new UncertainWriteFailure(ImportMessages::uncertain(), 0, $failure);
		}
	}
}
