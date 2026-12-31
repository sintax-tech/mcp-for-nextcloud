<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\{ImportMessages, ImportRefusals, RowWriteMessages, TablesText};
use OCA\Mcp\Modules\Tables\Writing\{RelationWriteGate, RowWriteRefusal, RowWriteTarget};

/**
 * Which column of the table each column of the file goes to, by its exact title. Every column of the file gets an explicit
 * answer for Tables, so nothing is matched, created or taken as a row id on its own.
 */
final readonly class ImportColumns {
	/** Most columns of the file, as in the immediate import of the Tables app. */
	public const MAX = 20;

	/**
	 * @param array<int, int> $matched column id by zero-based position in the file
	 * @param list<array{letter:string, title:string, reason:string}> $ignored columns of the file that are left out, and why
	 * @param list<string> $empty titles of the table columns the file does not fill
	 * @param array<int, array<string, mixed>> $config the answer for each position, in the form the Tables screen sends
	 */
	private function __construct(public array $matched, public array $ignored, public array $empty, public array $config) {
	}

	/**
	 * @param SheetData $sheet sheet to import
	 * @param RowWriteTarget $target table and its columns within the scope of the user
	 * @param RelationWriteGate $relations tells which related tables the user may read
	 * @param string $userId authenticated user UID
	 * @return self the columns
	 * @throws ToolFailure when the first line cannot be matched without doubt, asks to update rows, or leaves out a mandatory column
	 */
	public static function of(SheetData $sheet, RowWriteTarget $target, RelationWriteGate $relations, string $userId): self {
		$titles = self::titles($sheet);
		$byTitle = [];
		foreach ($target->columns as $id => $column) {
			$byTitle[trim((string)$column['title'])][] = $id;
		}
		$matched = $ignored = $config = $seen = [];
		foreach ($titles as $index => $title) {
			$letter = self::letter($index);
			if (isset($seen[$title])) {
				throw new ToolFailure(ImportRefusals::titleTwice($letter, TablesText::display($title)));
			}
			$seen[$title] = true;
			$ids = $byTitle[$title] ?? [];
			if (count($ids) > 1) {
				throw new ToolFailure(ImportRefusals::titleAmbiguous(TablesText::display($title)));
			}
			$column = $target->columns[$ids[0] ?? 0] ?? null;
			$reason = $column === null ? ImportMessages::unknownColumn() : self::unsupported($column, $target, $relations, $userId);
			if ($reason !== null) {
				$ignored[] = ['letter' => $letter, 'title' => TablesText::display($title), 'reason' => $reason];
				$config[$index] = ['action' => 'ignore'];
				continue;
			}
			$matched[$index] = $ids[0];
			$config[$index] = ['action' => 'exist', 'existColumn' => ['id' => $ids[0], 'label' => $column['title']]];
		}
		if ($matched === []) {
			throw new ToolFailure(ImportRefusals::noColumn());
		}
		$empty = [];
		foreach (array_diff_key($target->columns, array_flip($matched)) as $id => $column) {
			if ($target->isMandatory($id)) {
				throw new ToolFailure(ImportRefusals::mandatoryColumn(TablesText::display($column['title'])));
			}
			$empty[] = TablesText::display($column['title']);
		}
		return new self($matched, $ignored, $empty, $config);
	}

	/** @param int $index zero-based position of a column @return string its letter in a spreadsheet */
	public static function letter(int $index): string {
		$letter = '';
		for ($number = $index + 1; $number > 0; $number = intdiv($number - 1, 26)) {
			$letter = chr(65 + ($number - 1) % 26) . $letter;
		}
		return $letter;
	}

	/**
	 * @param SheetData $sheet sheet to import
	 * @return non-empty-list<string> the title of every used column
	 * @throws ToolFailure for a column without a title, a column of row ids or too many columns
	 */
	private static function titles(SheetData $sheet): array {
		// An empty text cell counts as used too: Tables would count it as an error of the import.
		$used = array_keys(array_filter($sheet->header, static fn (?string $title): bool => $title !== null));
		foreach ($sheet->rows as $cells) {
			$used = [...$used, ...array_keys($cells)];
		}
		if ($used === []) {
			throw new ToolFailure(ImportRefusals::noRow());
		}
		$width = max($used) + 1;
		if ($width > self::MAX) {
			throw new ToolFailure(ImportRefusals::tooManyColumns());
		}
		$titles = [];
		for ($index = 0; $index < $width; $index++) {
			$title = trim($sheet->header[$index] ?? '');
			if ($title === '') {
				throw new ToolFailure(ImportRefusals::noTitle(self::letter($index)));
			}
			if (mb_strtolower($title) === 'id') {
				throw new ToolFailure(ImportRefusals::idColumn(self::letter($index)));
			}
			$titles[] = $title;
		}
		return $titles;
	}

	/** @param array<string, mixed> $column column of the table @param RowWriteTarget $target table @param RelationWriteGate $relations related tables @param string $userId authenticated user UID @return string|null why a column of a file cannot fill it, null when it can */
	private static function unsupported(array $column, RowWriteTarget $target, RelationWriteGate $relations, string $userId): ?string {
		if ($column['type'] === 'usergroup') {
			return ImportMessages::peopleColumn();
		}
		if ($column['type'] === 'relation') {
			try {
				$relations->check($column, $userId, $target->version);
			} catch (RowWriteRefusal) {
				return RowWriteMessages::relationRefused();
			}
		}
		return null;
	}
}
