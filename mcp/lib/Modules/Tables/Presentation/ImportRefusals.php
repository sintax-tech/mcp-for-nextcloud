<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Tables\Importing\{ImportColumns, ImportRows};
use OCA\Mcp\Modules\Tables\Integration\{SheetArchive, SheetReader};

/** Why a file is not imported. Each one comes before the first effect and says so. */
final class ImportRefusals {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/** @return string another kind of file */
	public static function type(): string {
		return self::nothing(Translator::t('Only CSV and XLSX files can be imported.'));
	}

	/** @return string over the size limit, as a file or once an XLSX is expanded */
	public static function tooLarge(): string {
		return self::nothing(Translator::t('The file is too large: at most %1$d MB, and %2$d MB once an XLSX is expanded. Split it into smaller files.',
			[intdiv(SheetReader::MAX_BYTES, 1024 * 1024), intdiv(SheetArchive::MAX_EXPANDED, 1024 * 1024)]));
	}

	/** @return string a grid that is too big, even when most of it is empty */
	public static function tooManyCells(): string {
		return self::nothing(Translator::t('The sheets of the file span too many cells, empty and formatted ones included. Save the sheet to import as CSV, or copy only its rows into a new file.'));
	}

	/** @param string $cell cell, such as C5 @return string a formula, which Tables stores as text or calculates */
	public static function formula(string $cell): string {
		return self::nothing(Translator::t('Cell %s has a formula. Depending on the column, Tables would store its text or calculate it. Save the sheet with values only, for example as CSV, and import that file.', [$cell]));
	}

	/** @return string a formula in a sheet that would not be imported: only the open one is, but the file is read whole */
	public static function formulaElsewhere(): string {
		return self::nothing(Translator::t('Another sheet of the file has formulas. Only the sheet that was open is imported: save it alone, with values only, for example as CSV, and import that file.'));
	}

	/** @return string a file the server has no memory for */
	public static function memory(): string {
		return self::nothing(Translator::t('The server does not have enough free memory to read this file safely. Save only the sheet to import as CSV, or split it into smaller files. An administrator can raise the PHP memory limit.'));
	}

	/** @return string a file the library of Tables does not read */
	public static function unreadable(): string {
		return self::nothing(Translator::t('Tables cannot read this file. Check that it opens as a spreadsheet and has no password.'));
	}

	/** @return string a CSV in another encoding */
	public static function encoding(): string {
		return self::nothing(Translator::t('The CSV file is not in UTF-8, so its accents would be wrong in the table. Save it as “CSV UTF-8”.'));
	}

	/** @return string no line below the titles has data */
	public static function noRow(): string {
		return self::nothing(Translator::t('The file has no row to import. The first line holds the column titles and the rows come below it.'));
	}

	/** @param int $count rows of the file @return string over the row limit */
	public static function tooManyRows(int $count): string {
		return self::nothing(Translator::t('The file has %1$d rows and one import takes at most %2$d. Split it into smaller files.', [$count, ImportRows::MAX]));
	}

	/** @return string over the column limit */
	public static function tooManyColumns(): string {
		return self::nothing(Translator::t('The file has more than %d columns. Remove the ones that are not needed.', [ImportColumns::MAX]));
	}

	/** @param string $letter column of the file @return string a used column with an empty first cell */
	public static function noTitle(string $letter): string {
		return self::nothing(Translator::t('Column %s of the file has no title in the first line.', [$letter]));
	}

	/** @param string $letter column of the file @return string the column Tables would take for ids of rows to update */
	public static function idColumn(string $letter): string {
		return self::nothing(Translator::t('Column %s of the file is titled ID. Tables takes it for the ids of existing rows and would change them. This tool only adds rows: remove or rename that column.', [$letter]));
	}

	/** @param string $letter column of the file @param string $title inert title @return string a title used twice in the file */
	public static function titleTwice(string $letter, string $title): string {
		return self::nothing(Translator::t('Column %1$s of the file repeats the title “%2$s”.', [$letter, $title]));
	}

	/** @param string $title inert title @return string a title two columns of the table have */
	public static function titleAmbiguous(string $title): string {
		return self::nothing(Translator::t('The table has more than one column titled “%s”, so it is not clear which one to fill.', [$title]));
	}

	/** @return string no title of the file fits the table */
	public static function noColumn(): string {
		return self::nothing(Translator::t('No column of the file can fill a column of the table. The titles in the first line must be the same as in the table.'));
	}

	/** @param string $title inert title @return string a mandatory column the file does not fill */
	public static function mandatoryColumn(string $title): string {
		return self::nothing(Translator::t('The file does not fill the mandatory column “%s”, so Tables would add no row.', [$title]));
	}

	/** @param int $line line of the first refused row @param string $reason why @return string no row would enter */
	public static function nothingToAdd(int $line, string $reason): string {
		return self::nothing(Translator::t('Tables would refuse every row of the file. Line %1$d: %2$s', [$line, $reason]));
	}

	/** @param string $reason refusal @return string the same, saying that nothing happened */
	private static function nothing(string $reason): string {
		return $reason . ' ' . Translator::t('Nothing was changed.');
	}
}
