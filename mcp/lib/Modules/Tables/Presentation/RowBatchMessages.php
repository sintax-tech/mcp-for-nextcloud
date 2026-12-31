<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Batch\BatchPlan;

/** The strings of tables_create_rows: fixed English for the model, and translated plan, refusals and receipt for the user. */
final class RowBatchMessages {
	/** Description of tables_create_rows in tools/list. */
	public const TOOL = 'Creates 1 to 30 rows, in order, in one table (table_id) or one view (view_id) the authenticated user may add rows to '
		. 'and whose table they may read, with one plan and one confirmation. Each row takes the same cells as tables_create_row. '
		. 'One row that cannot be created refuses the whole list before anything is written. After that it is not all or nothing: '
		. 'the receipt lists each row by its zero-based index as applied (with its id), failed, uncertain or not_attempted. '
		. 'Without confirm the answer is the plan only; show it, ask, and repeat with confirm: true and its plan_state. A table '
		. 'owned by somebody else also needs confirm_shared: true. If the table got or lost rows since the plan, nothing is '
		. 'written and a new plan comes back, so repeating an approved list does not add its rows twice.';

	/** Description of the rows argument. */
	public const ROWS = 'The new rows, in order: a list of 1 to 30 objects {cells}. Split a longer list into several calls. '
		. 'For the rows of a CSV or XLSX file, use tables_import_file if it is available, or the import of the Tables app.';

	/** Guide note of the batch. */
	public const GUIDE_NOTE = 'For several new rows in the same table or view, use tables_create_rows once instead of repeating tables_create_row: '
		. 'one plan and one confirmation for up to 30 rows given in the conversation. For a CSV or XLSX file, use tables_import_file if it '
		. 'is available, or the import of the Tables app, instead of copying it row by row. After an incomplete receipt, look at the uncertain rows in the table '
		. 'and plan again with only the missing ones, never the whole list. Equal rows are allowed; the plan points them out.';

	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/** @return string rule of the list argument, with the way out for a longer one */
	public static function rowsRule(): string {
		return Translator::t('1 to %d rows, each with its cells. Split a longer list into several calls, or import the file in the Tables app.', [BatchPlan::MAX_ITEMS]);
	}

	/** @param int $count how many rows @param string $name table or view @return string title of the plan */
	public static function planTitle(int $count, string $name): string {
		return Translator::n('Create %1$d row in “%2$s”', 'Create %1$d rows in “%2$s”', $count, [$count, $name]);
	}

	/** @return string message of the plan */
	public static function plan(): string {
		return Translator::t('Nothing was saved yet: these are the rows Tables would create.');
	}

	/** @param int $total rows the table has now @return string line of the plan */
	public static function total(int $total): string {
		return Translator::t('Rows in the table now: %d', [$total]);
	}

	/** @return string warning of a plan that replaces the approved one */
	public static function changed(): string {
		return Translator::t('The table changed since the plan, so nothing was created and this is the new plan. A row added or removed by anyone counts as a change. If this list was already sent, check the table first: some of its rows may be there.');
	}

	/** @param list<list<int>> $groups zero-based positions of equal rows @return string warning that names them */
	public static function equalRows(array $groups): string {
		return Translator::t('These rows of the list are equal: %s. Each one will be created.', [implode('; ', array_map(
			static fn (array $group): string => implode(', ', array_map(static fn (int $index): int => $index + 1, $group)), $groups))]);
	}

	/** @return string refusal while another list holds the table */
	public static function busy(): string {
		return Translator::t('Another list of rows is being created in this table. Nothing was changed; try again in a moment.');
	}

	/** @return string refusal where the locking of the server excludes nobody */
	public static function lockingUnavailable(): string {
		return Translator::t('Creating a list of rows needs the file locking of the server, which is disabled here; nothing was changed. An administrator can enable it. Rows can still be created one at a time with tables_create_row.');
	}

	/** @return string refusal without the right to read the table */
	public static function totalUnreadable(): string {
		return Translator::t('A list of rows needs permission to read the whole table, to notice a repeated list. Nothing was changed. Create the rows one at a time with tables_create_row.');
	}

	/** @return string refusal when Tables cannot tell how many rows there are */
	public static function totalUnconfirmed(): string {
		return Translator::t('Tables could not confirm how many rows the table has. Nothing was changed; try again in a moment.');
	}

	/** @return string a unique value that another row has */
	public static function valueTaken(): string {
		return Translator::t('Another row already has this value in a column that takes each value only once.');
	}

	/** @return string a unique value a view fills in by itself; it names neither the column nor the value */
	public static function hiddenValueTaken(): string {
		return Translator::t('This view fills in a value that may exist only once, and it is already taken or would repeat in this list. Add the rows to the table instead of the view.');
	}

	/** @param int $index zero-based position of the earlier row @return string a unique value given twice */
	public static function valueRepeated(int $index): string {
		return Translator::t('Row %d of the list has the same value in a column that takes each value only once.', [$index + 1]);
	}

	/** @return string the approved table, view or columns are gone */
	public static function targetChanged(): string {
		return Translator::t('The table, the view or its columns changed.');
	}

	/** @return string the user may no longer do in the table what the list needs */
	public static function accessChanged(): string {
		return Translator::t('Your access to this table changed.');
	}

	/** @return string the policy could not be read */
	public static function policyUnavailable(): string {
		return Translator::t('The access policy could not be read.');
	}

	/** @return string no further row after one that Tables did not confirm */
	public static function stoppedUncertain(): string {
		return Translator::t('A row could not be confirmed.');
	}
}
