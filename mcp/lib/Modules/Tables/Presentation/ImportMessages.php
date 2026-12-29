<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\L10n\Translator;

/** The strings of tables_import_file: fixed English for the model, and translated plan and receipt for the user. */
final class ImportMessages {
	/** Description of tables_import_file in tools/list. */
	public const TOOL = 'Adds the rows of one CSV or XLSX file of the user\'s Files (path) to one table (table_id), with the import of the Tables '
		. 'app. It needs tables.import_file and files.read. The first line of the sheet holds the column titles, and each one fills the '
		. 'table column with exactly the same title; other columns are ignored. It only adds rows: it never updates rows or creates columns. '
		. 'At most 200 rows, 20 columns and 2 MB; split a larger file. Without confirm the answer is the plan: which columns are '
		. 'used and ignored, how many rows enter, the first ones as Tables will store them, and every row or value Tables cannot take; '
		. 'show it, ask, and repeat with confirm: true and its plan_state. A file or table that changed since the plan is not '
		. 'imported. A file with formulas, in any of its sheets, is refused: it has to be saved with values only, for example as CSV. It is not all or nothing and cannot be undone in bulk. When the plan says shared, it also needs confirm_shared: true.';

	/** Description of the path argument. */
	public const PATH = 'Path of the CSV or XLSX file in the user\'s Files, as files_list returns it. In an XLSX, the sheet that was open when it was saved is used.';

	/** Description of confirm_shared. */
	public const CONFIRM_SHARED = 'Set to true, after the user agreed, when the plan says shared: other people have access to the table and will see the new rows.';

	/** Guide note of the import. */
	public const GUIDE_NOTE = 'tables_import_file adds the rows of a CSV or XLSX file that is in Files to a table, with one plan and one confirmation. '
		. 'Use it instead of reading the file and creating its rows. Read to the user which columns are ignored, which rows are left out and '
		. 'which values Tables stores differently: Tables reads "1,5" as 1 and 00123 as 123, for example. If the answer is uncertain or never arrives, '
		. 'look at the table first; importing the file again adds its rows twice.';

	/** Prevents construction of these static messages. */
	private function __construct() {
	}

	/** @param int $count rows that enter @param string $name inert table @return string title of the plan */
	public static function planTitle(int $count, string $name): string {
		return Translator::n('Import %1$d row into “%2$s”', 'Import %1$d rows into “%2$s”', $count, [$count, $name]);
	}

	/** @return string message of the plan */
	public static function plan(): string { return Translator::t('Nothing was imported yet: this is what Tables would do with the file.'); }

	/** @return string warning of a plan that replaces the approved one */
	public static function changed(): string {
		return Translator::t('The file, the table or its rows changed since the plan, so nothing was imported and this is the new plan. If this file was already sent, check the table first: its rows may be there.');
	}

	/** @param string $path inert path @param string $size readable size @return string line of the plan */
	public static function file(string $path, string $size): string { return Translator::t('File: %1$s (%2$s)', [$path, $size]); }

	/** @param string $title inert title @return string line of the plan */
	public static function sheet(string $title): string { return Translator::t('Sheet: %s', [$title]); }

	/** @param array{inFile:int, toAdd:int, toSkip:int, withoutData:int, inTable:int} $rows counts @return string line of the plan */
	public static function counts(array $rows): string {
		return Translator::t('Rows in the file: %1$d. To add: %2$d. Left out: %3$d. Lines without data: %4$d.', [$rows['inFile'], $rows['toAdd'], $rows['toSkip'], $rows['withoutData']]);
	}

	/** @param string $letter column of the file @param string $column inert column of the table @return string line of the plan */
	public static function used(string $letter, string $column): string { return Translator::t('Column %1$s fills %2$s', [$letter, $column]); }

	/** @param string $letter column of the file @param string $title inert title @param string $reason why @return string line of the plan */
	public static function ignored(string $letter, string $title, string $reason): string { return Translator::t('Column %1$s is ignored, %2$s: %3$s', [$letter, $title, $reason]); }

	/** @param string $columns inert columns @return string line of the plan */
	public static function notFilled(string $columns): string { return Translator::t('Columns of the table the file does not fill: %s', [$columns]); }

	/** @param int $line line of the file @return string how a line is named */
	public static function line(int $line): string { return Translator::t('Line %d', [$line]); }

	/** @param int $line line of the file @param string $reason inert reason @return string line of the plan */
	public static function skipped(int $line, string $reason): string { return Translator::t('Line %1$d will be left out: %2$s', [$line, $reason]); }

	/** @param int $count further lines @return string end of a list that was cut */
	public static function moreSkipped(int $count): string { return Translator::n('%d more line will be left out.', '%d more lines will be left out.', $count, [$count]); }

	/** @param string $column inert column @param int $count cells @param string $examples inert examples @return string line of the plan */
	public static function stored(string $column, int $count, string $examples): string { return Translator::t('%1$s, values stored differently: %2$d. For example, %3$s', [$column, $count, $examples]); }

	/** @param string $column inert column @param int $count cells @param string $examples inert examples @return string line of the plan */
	public static function left(string $column, int $count, string $examples): string { return Translator::t('%1$s, values Tables cannot read and leaves empty: %2$d. For example, %3$s', [$column, $count, $examples]); }

	/** @param int $line line of the file @param string $value inert value @return string one example */
	public static function example(int $line, string $value): string { return Translator::t('line %1$d: %2$s', [$line, $value]); }

	/** @return string a column of the file with no counterpart */
	public static function unknownColumn(): string { return Translator::t('The table has no column with this title.'); }

	/** @return string a column Tables cannot fill from a file */
	public static function peopleColumn(): string { return Translator::t('Tables cannot fill a column of people from a file.'); }

	/** @param int $length most characters @return string why a row is left out */
	public static function tooLong(int $length): string { return Translator::t('The text is longer than %d characters.', [$length]); }

	/** @return string why a row is left out */
	public static function outOfRange(): string { return Translator::t('The number is outside the limits of the column.'); }

	/** @return string why a line is left out: Tables skips a line whose only values are a zero or a no */
	public static function onlyZero(): string { return Translator::t('Its only value is a zero or a no, and Tables takes such a line for an empty one.'); }

	/** @return string why a line is left out: Tables sees no data in it */
	public static function onlyIgnored(): string { return Translator::t('It only has values in columns that are ignored.'); }

	/** @param int $count lines @return string note of the plan */
	public static function linesOutside(int $count): string {
		return Translator::n('%d line only has values in ignored columns, so it does not enter but counts toward the limit of rows.', '%d lines only have values in ignored columns, so they do not enter but count toward the limit of rows.', $count, [$count]);
	}

	/** @param int $id row @return string a related row the file names by its number */
	public static function relatedRow(int $id): string { return Translator::t('row %d', [$id]); }

	/** @return string a checked box */
	public static function yes(): string { return Translator::t('yes'); }

	/** @return string an unchecked box */
	public static function no(): string { return Translator::t('no'); }

	/** @param int $count rows @return string warning */
	public static function willSkip(int $count): string {
		return Translator::n('Tables will leave out %d row of the file.', 'Tables will leave out %d rows of the file.', $count, [$count]);
	}

	/** @return string warning */
	public static function willDiffer(): string { return Translator::t('Some values will not be stored as they are in the file. Check them before you agree.'); }

	/** @return string note */
	public static function onlyAdds(): string { return Translator::t('Rows are only added. No existing row is changed and no column is created.'); }

	/** @return string note */
	public static function noUndo(): string { return Translator::t('An import cannot be undone in bulk: the rows can only be deleted one by one.'); }

	/** @return string note */
	public static function notifies(): string { return Translator::t('Each new row may appear in Activity and notify people with access to the table.'); }

	/** @return string note */
	public static function partial(): string { return Translator::t('This is not all or nothing: the other rows enter without the ones left out.'); }

	/** @return string who else sees the rows of an own table */
	public static function sharedOwn(): string { return Translator::t('Other people may have access to this table, through a share or an application, and will see the new rows.'); }

	/** @return string note when the shares or applications could not be read */
	public static function audienceIncomplete(): string { return DeletionMessages::audienceIncomplete(); }

	/** @return string refusal when the import service cannot be built */
	public static function notStarted(): string { return Translator::t('The import of Tables is not available.') . ' ' . Translator::t('Nothing was changed.'); }

	/** @return string how to go on after an incomplete import */
	public static function recovery(): string { return Translator::t('Do not import the whole file again. Check the table, then add only the rows still missing.'); }

	/** @return string a started import without an answer */
	public static function uncertain(): string {
		return Translator::t('Tables started the import and did not confirm how it ended, so some or all of the rows may be in the table. Check the table before anything else: importing the file again can add its rows twice.');
	}

	/** @param int $before rows in the plan @param int $after rows now @return string what is known after a broken import */
	public static function totals(int $before, int $after): string { return Translator::t('The table had %1$d rows before the import and has %2$d now.', [$before, $after]); }

	/** @return string receipt note */
	public static function unexpected(): string { return Translator::t('Tables reports changed rows or new columns, which this import should not make. Check the table.'); }

	/** @return string receipt note */
	public static function linesUnknown(): string { return Translator::t('The result is not the one in the plan, and Tables does not say which lines it left out. Compare the table with the file.'); }

	/** @return string receipt note */
	public static function notReadBack(): string { return Translator::t('The new rows could not be read back, so it is not known which lines are in the table. Compare the table with the file.'); }

	/** @return string receipt note */
	public static function audienceChanged(): string {
		return Translator::t('Who can see the table changed while the rows were being added, or could not be checked again. The rows Tables counted may be there and seen by people the plan did not take into account. Check the sharing of the table.');
	}

	/** @param int $count cells @return string receipt note */
	public static function cellsEmpty(int $count): string {
		return Translator::n('Tables could not read %d value and left its cell empty.', 'Tables could not read %d values and left their cells empty.', $count, [$count]);
	}

	/** @return string receipt note */
	public static function totalDiffers(): string { return Translator::t('The number of rows in the table does not match this import, so somebody else may have added or deleted rows at the same time.'); }
}
