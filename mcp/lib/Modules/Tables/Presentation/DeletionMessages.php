<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\L10n\Translator;

/** Every string of the two deletions: the descriptions are fixed English read by the model, the rest is translated. */
final class DeletionMessages {
	/** Description of tables_delete_row in tools/list. */
	public const TOOL_ROW = 'Deletes one row (row_id) for good, through one table (table_id) or one view (view_id) that shows it, with the '
		. 'native delete permission of that table or view. Tables has no trash: the row cannot be restored, and the columns the view '
		. 'does not show go too. Without confirm the answer is the plan with every value of the row the user can see and the rows of '
		. 'other tables that relate to it, as far as the user can see them; show it, ask, and repeat with confirm: true and its '
		. 'plan_state. A row that changed since the plan is not deleted. When the plan says shared, it also needs confirm_shared: true.';

	/** Description of tables_delete_view in tools/list. */
	public const TOOL_VIEW = 'Deletes one view (view_id) for good, for a user who manages it. The rows stay in the table; the saved columns, '
		. 'filter and sort of the view, its shares and its place in applications are lost and cannot be restored. Without confirm the '
		. 'answer is the plan with the saved filter, the shares that go with it, who loses access, and the applications the user can see that show the view; show it, ask, and '
		. 'repeat with confirm: true and its plan_state. A view that changed since the plan is not deleted. When the plan '
		. 'says shared, it also needs confirm_shared: true.';

	/** Description of confirm_shared. */
	public const CONFIRM_SHARED = 'Set to true, after the user agreed, when the plan says shared: the table belongs to somebody else, or '
		. 'a share or an application gives others access to it. Everybody with access sees the deletion.';

	/** Guide note of the deletions. */
	public const GUIDE_NOTE = 'tables_delete_row deletes one row and tables_delete_view one view per call, for good: Tables has no trash. '
		. 'Read the plan to the user, with the values of the row or who loses access to the view. The relations and applications in it '
		. 'are the ones the user can see; there may be others. There is no tool to delete a table or a column, nor several rows in one call.';

	/** Prevents construction of these static messages. */
	private function __construct() {
	}

	/** @param bool $owned whether the table is the user's own @return string who else sees the deletion */
	public static function shared(bool $owned): string {
		return $owned ? Translator::t('Other people may have access, through a share or an application: everybody who has it sees the deletion.') : RowWriteMessages::shared();
	}

	/** @return string note when the shares or applications could not be read */
	public static function audienceIncomplete(): string { return Translator::t('Not every share and application could be checked, so it is not known who else has access.'); }

	/** @param int $group group of rules, from 1 @param string $rules its inert rules @return string one group of the saved filter */
	public static function filter(int $group, string $rules): string { return Translator::t('Saved filter, group %1$s: %2$s', [(string)$group, $rules]); }

	/** @return string how the groups of a filter combine */
	public static function filterGroups(): string { return Translator::t('A row is in the view when it meets every rule of at least one group of the saved filter.'); }

	/** @return string a rule on a column the user cannot see */
	public static function hiddenRule(): string { return Translator::t('a rule you cannot see'); }

	/** @param string $who inert receiver @return string a share that goes, with no proof that the access goes too */
	public static function mayLoseAccess(string $who): string { return Translator::t('Share removed, may lose access: %s', [$who]); }

	/** @param string $who inert receiver @return string a share that goes, for who has the table or another view */
	public static function keepsAccess(string $who): string { return Translator::t('Share removed, still has access another way: %s', [$who]); }

	/** @return string message of a row plan */
	public static function rowPlan(): string { return Translator::t('Nothing was deleted yet. Tables has no trash: once deleted, this row cannot be restored.'); }

	/** @return string message of a view plan */
	public static function viewPlan(): string { return Translator::t('Nothing was deleted yet. Tables has no trash: once deleted, this view cannot be restored.'); }

	/** @return string note that a row is deleted with the values the plan cannot show */
	public static function wholeRow(): string { return Translator::t('The whole row is deleted, including columns that are not shown here.'); }

	/** @return string note about relations that were looked for */
	public static function usesVisibleOnly(): string { return Translator::t('Only relations in tables and views you can open were checked. Other tables may also use this row.'); }

	/** @return string note about relation columns that were looked for */
	public static function viewUsesVisibleOnly(): string { return Translator::t('Only relations in tables and views you can open were checked. Other tables may also use this view.'); }

	/** @return string note when part of what the user can open was not checked */
	public static function usesIncomplete(): string { return Translator::t('Not every table and view you can open could be checked for relations, so some may be missing here.'); }

	/** @return string warning of a row other rows point to */
	public static function rowUsed(): string { return Translator::t('Other rows are related to this row. Their relation will lead to a row that no longer exists.'); }

	/** @return string warning of a view relation columns take rows from */
	public static function viewUsed(): string { return Translator::t('Relation columns take their rows from this view. They will lead to a view that no longer exists.'); }

	/** @return string note that a view holds no rows */
	public static function rowsStay(): string { return Translator::t('The rows stay in the table.'); }

	/** @return string note when the other accesses of the recipients are unknown */
	public static function tableAccessUnknown(): string { return Translator::t('You do not manage the table, so some of these people may still have access to it another way.'); }

	/** @return string note about applications that were looked for */
	public static function applicationsVisibleOnly(): string { return Translator::t('Only applications you can open are listed. Others may also show this view.'); }

	/** @return string warning of a new row plan */
	public static function rowChanged(): string { return Translator::t('The row, its table or view, or what uses it changed since the plan, so nothing was deleted. This is the new plan.'); }

	/** @return string warning of a new view plan */
	public static function viewChanged(): string { return Translator::t('The view, or who and what uses it, changed since the plan, so nothing was deleted. This is the new plan.'); }

	/** @param int $id row @return string failure when the row is still there */
	public static function rowKept(int $id): string { return Translator::t('Tables did not delete row %s: it is still there.', [(string)$id]); }

	/** @param int $id row @return string failure when the row cannot be read again */
	public static function rowUncertain(int $id): string { return Translator::t('It could not be confirmed whether row %s was deleted. Look for it with tables_list_rows before repeating.', [(string)$id]); }

	/** @param int $id view @return string failure when the view is still there */
	public static function viewKept(int $id): string { return Translator::t('Tables did not delete view %s: it is still there, but it may have lost its shares or its place in applications. Check it in Tables.', [(string)$id]); }

	/** @param int $id view @return string failure when the view cannot be read again */
	public static function viewUncertain(int $id): string { return Translator::t('It could not be confirmed whether view %s was deleted. Look for it with tables_list_views before repeating.', [(string)$id]); }

	/** @return string receipt note when Tables failed after the deletion */
	public static function deletedThenFailed(): string { return Translator::t('It was deleted, but Tables then reported an error, so its Activity entry or notifications may be missing.'); }

	/** @param string $table inert title @return string plan line with the table of a view */
	public static function ofTable(string $table): string { return Translator::t('Table: %s', [$table]); }

	/** @param string $who inert recipient @return string plan line */
	public static function losesAccess(string $who): string { return Translator::t('Loses access: %s', [$who]); }

	/** @param string $name inert name @return string plan line */
	public static function inApplication(string $name): string { return Translator::t('Leaves the application: %s', [$name]); }

	/** @param string $place inert table or view @param string $column inert column @param string $rows how many @return string plan line */
	public static function usedByRows(string $place, string $column, string $rows): string {
		return Translator::t('Related rows in %1$s, column %2$s: %3$s', [$place, $column, $rows]);
	}

	/** @param string $place inert table or view @param string $column inert column @return string plan line */
	public static function usedByColumn(string $place, string $column): string { return Translator::t('Used by the relation in %1$s, column %2$s', [$place, $column]); }

	/** @param string $name inert name @return string a group */
	public static function group(string $name): string { return Translator::t('group %s', [$name]); }

	/** @param string $name inert name @return string a team */
	public static function team(string $name): string { return Translator::t('team %s', [$name]); }

	/** @return string a public link, without its address */
	public static function publicLink(): string { return Translator::t('everybody with the public link'); }

	/** @return string a share with another server */
	public static function remoteServer(): string { return Translator::t('people on another server'); }
}
