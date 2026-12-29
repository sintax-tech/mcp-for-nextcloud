<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\{ImportValues, SheetReader};
use OCA\Mcp\Modules\Tables\Presentation\{ImportMessages, ImportRefusals, RowWriteMessages, TablesMessages, TablesText};
use OCA\Mcp\Modules\Tables\Reading\RowCellText;
use OCA\Mcp\Modules\Tables\TablesLinks;
use OCA\Mcp\Modules\Tables\Writing\RelationWriteGate;
use OCA\Mcp\Platform\FileAccess\{AttachmentFiles, PathGuard};

/** Reads the file and the table, and tells what the import of Tables would add, without writing. */
final class ImportPlan {
	/** Tool whose plans these are. */
	public const TOOL = 'tables_import_file';
	/** Lines of the file shown with their values. */
	private const SAMPLE = 5;
	/** Lines left out that are listed one by one. */
	private const LISTED = 20;

	/**
	 * @param AttachmentFiles $files reads files under every gate of files_read
	 * @param SheetReader $sheets reads the sheet as Tables does
	 * @param ImportTargets $targets reads the table
	 * @param RelationWriteGate $relations related tables the user may read
	 * @param ImportValues $values parsers of the columns
	 * @param TablesLinks $links links into the Tables app
	 * @param PlanState $states plan states of the instance
	 */
	public function __construct(private AttachmentFiles $files, private SheetReader $sheets, private ImportTargets $targets, private RelationWriteGate $relations,
		private ImportValues $values, private TablesLinks $links, private PlanState $states) {
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments
	 * @param string $userId authenticated user UID
	 * @return ImportDecision the plan and what its confirmed call needs
	 * @throws ToolFailure when the file or the table may not be read, or Tables would import something else than the file says
	 */
	public function read(array $arguments, string $userId): ImportDecision {
		$tableId = (int)$arguments['table_id'];
		$target = $this->targets->read($tableId, $userId);
		$table = $target->table;
		$path = PathGuard::normalize((string)$arguments['path'], 'path');
		if (!SheetReader::accepts($path)) {
			throw new ToolFailure(ImportRefusals::type());
		}
		[$source] = $this->files->inspect($userId, [$path]);
		if ($source['size'] > SheetReader::MAX_BYTES) {
			throw new ToolFailure(ImportRefusals::tooLarge());
		}
		$this->sheets->assertRoom($source['name'], $source['size']);
		[$content] = $this->files->contents($userId, [$source], SheetReader::MAX_BYTES);
		$sheet = $this->sheets->read($source['name'], $content);
		$columns = ImportColumns::of($sheet, $table, $this->relations, $userId);
		$rows = new ImportRows($sheet, $columns->matched, $table->columns, $this->values->of($table, $columns->matched, $userId));
		$hash = hash('sha256', $content);
		$state = $this->states->of(self::TOOL, $userId, ['source' => $source, 'sha256' => $hash, 'sheet' => $sheet->title, 'table' => $target->state(),
			'config' => $columns->config, 'added' => $rows->added, 'skipped' => $rows->skipped, 'changed' => $rows->changed, 'emptied' => $rows->emptied, 'blank' => $rows->blank]);
		$warnings = self::warnings($rows);
		return new ImportDecision($tableId, SheetReader::extension($source['name']), $source, $content, $target, $columns->config, $rows, [
			'action' => self::TOOL,
			'target' => ['tableId' => $tableId, 'url' => $this->links->table($tableId), 'title' => TablesText::display($target->title)],
			'file' => ['path' => $path, 'size' => $source['size'], 'etag' => $source['etag'], 'sha256' => $hash] + ($sheet->title === '' ? [] : ['sheet' => TablesText::display($sheet->title)]),
			'rows' => ['inFile' => $rows->total(), 'toAdd' => count($rows->added), 'toSkip' => count($rows->skipped), 'withoutData' => $rows->blank, 'inTable' => $target->total],
			'columns' => self::columns($columns, $table->columns),
			'ignored' => $columns->ignored,
			'notFilled' => $columns->empty,
			'sample' => self::sample($rows, $table->columns),
			'skipped' => self::skipped($rows),
			'differences' => self::differences($rows, $table->columns),
			'notes' => [...self::notes($rows), ...self::sharedNotes($target->audience, $table->ownedByCaller)],
			'message' => ImportMessages::plan(),
			'recoverable' => false,
			PlanState::ARGUMENT => $state,
			'notice' => TablesMessages::UNTRUSTED_NOTICE,
		] + ($target->audience['shared'] ? ['shared' => true] : []) + ($warnings === [] ? [] : ['warnings' => $warnings]));
	}

	/**
	 * The last look at the table, right before the rows enter and once this import was counted.
	 *
	 * @param ImportDecision $decision approved import
	 * @param string $userId authenticated user UID
	 * @return bool whether the table, its columns, its rows and who else has it are still the ones of the plan
	 */
	public function isCurrentTable(ImportDecision $decision, string $userId): bool {
		return $this->targets->read($decision->tableId, $userId)->state() === array_replace($decision->target->state(), ['run' => $decision->target->run + 1]);
	}

	/**
	 * The last look at the file, under every gate of files_read. The right to read the approved one says nothing about another
	 * one that took its place, so it has to be the same file with the same bytes.
	 *
	 * @param ImportDecision $decision approved import
	 * @param string $userId authenticated user UID
	 * @return bool whether it is still the file of the plan
	 * @throws ToolFailure when it is gone or out of reach
	 */
	public function isCurrentFile(ImportDecision $decision, string $userId): bool {
		[$source] = $this->files->inspect($userId, [$decision->source['path']]);
		return $source['fileId'] === $decision->source['fileId'] && $source['size'] === $decision->source['size']
			&& $this->files->contents($userId, [$source], SheetReader::MAX_BYTES) === [$decision->content];
	}

	/** @param ImportDecision $decision import that just ran @param string $userId authenticated user UID @return bool whether the people who had the table when it was approved are the ones who have it now; false when that cannot be read */
	public function sameAudience(ImportDecision $decision, string $userId): bool {
		try {
			return $this->targets->read($decision->tableId, $userId)->sameAudience($decision->target);
		} catch (\Throwable) {
			return false;
		}
	}

	/** @param ImportRows $rows lines @param int $limit most entries @return list<array{line:int, reason:string}> the first lines left out */
	public static function skipped(ImportRows $rows, int $limit = self::LISTED): array {
		$skipped = [];
		foreach (array_slice($rows->skipped, 0, $limit, true) as $line => $reason) {
			$skipped[] = ['line' => $line, 'reason' => $reason];
		}
		return $skipped;
	}

	/** @param ImportColumns $columns columns of the file @param array<int, array<string, mixed>> $all columns of the table @return list<array{letter:string, columnId:int, column:string}> where each used one goes */
	private static function columns(ImportColumns $columns, array $all): array {
		return array_map(static fn (int $index, int $id): array => ['letter' => ImportColumns::letter($index), 'columnId' => $id,
			'column' => TablesText::display($all[$id]['title'])], array_keys($columns->matched), $columns->matched);
	}

	/** @param ImportRows $rows lines @param array<int, array<string, mixed>> $columns columns of the table @return list<array{line:int, cells:list<array<string, mixed>>}> the first rows, with the values Tables keeps */
	private static function sample(ImportRows $rows, array $columns): array {
		$text = new RowCellText();
		$sample = [];
		foreach (array_slice($rows->added, 0, self::SAMPLE, true) as $line => $values) {
			$cells = [];
			foreach ($values as $id => $value) {
				$shown = $value === null || $value === '' || $value === [] ? '' : $rows->related[$line][$id] ?? ImportedText::stored($columns[$id], $value);
				$cells[] = $text->cell($id, $shown) + ['column' => TablesText::display($columns[$id]['title'])];
			}
			$sample[] = ['line' => $line, 'cells' => $cells];
		}
		return $sample;
	}

	/** @param ImportRows $rows lines @param array<int, array<string, mixed>> $columns columns of the table @return list<array<string, mixed>> per column, the cells Tables keeps with another value or leaves empty */
	private static function differences(ImportRows $rows, array $columns): array {
		$differences = [];
		foreach (['changed' => $rows->changed, 'emptied' => $rows->emptied] as $kind => $found) {
			foreach ($found as $id => $cells) {
				$differences[] = ['columnId' => $id, 'column' => TablesText::display($columns[$id]['title']), 'kind' => $kind] + $cells;
			}
		}
		return $differences;
	}

	/** @param ImportRows $rows lines @return list<array{message:string}> what a person should look at before agreeing */
	private static function warnings(ImportRows $rows): array {
		return array_map(static fn (string $message): array => ['message' => $message], array_values(array_filter([
			$rows->skipped === [] ? null : ImportMessages::willSkip(count($rows->skipped)),
			$rows->changed === [] && $rows->emptied === [] ? null : ImportMessages::willDiffer(),
		])));
	}

	/** @param ImportRows $rows lines @return list<string> what holds for every import */
	private static function notes(ImportRows $rows): array {
		return [ImportMessages::onlyAdds(), ImportMessages::noUndo(), ImportMessages::notifies(), ...($rows->outside === 0 ? [] : [ImportMessages::linesOutside($rows->outside)]),
			...($rows->skipped === [] ? [] : [ImportMessages::partial()])];
	}

	/** @param array{shared:bool, complete:bool} $audience who may have the table @param bool $owned whether it is the user's own @return list<string> who else sees the rows */
	private static function sharedNotes(array $audience, bool $owned): array {
		return [...($audience['shared'] ? [self::shared($owned)] : []), ...($audience['complete'] ? [] : [ImportMessages::audienceIncomplete()])];
	}

	/** @param bool $owned whether the table is the user's own @return string who else sees the rows */
	public static function shared(bool $owned): string {
		return $owned ? ImportMessages::sharedOwn() : RowWriteMessages::shared();
	}
}
