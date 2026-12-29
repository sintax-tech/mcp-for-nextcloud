<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Activity;

/** Independently checked native identities in the write effect transcripts. */
final class ActivityTargetReceipts {
	private function __construct() {}

	/** The verified effect transcripts and their separately checked native identities. Null step means a direct receipt. */
	public const CASES = [
		['calendar.create-event.json', 'confirmed', 'event', '<drawn-uid#1>', '/remote.php/dav/calendars/alice/personal/'],
		['calendar.move-event.json', 'confirmed', 'event', 'quinzenal', '/remote.php/dav/calendars/alice/work/'],
		['calendar.transfer-event.json', 'confirmed', 'event', 'entrega', '/remote.php/dav/calendars/alice/team_shared_by_bob/'],
		['calendar.invite-guests.json', 'confirmed', 'event', 'revisao', '/remote.php/dav/calendars/alice/personal/'],
		['deck.add-dependency.json', 'confirmed', 'card', 7, null],
		['deck.clone-card.json', 'confirmed', 'card', 100, null],
		['deck.create-card-shared.json', 'confirmed', 'card', 100, null],
		['deck.create-comment.json', 'confirmed', 'card', 70, null],
		['deck.edit-card.json', 'confirmed', 'card', 7, null],
		['deck.edit-card-labels.json', 'confirmed', 'card', 7, null],
		['deck.edit-comment.json', 'confirmed', 'card', 70, null],
		['deck.move-card.json', 'confirmed', 'card', 7, null],
		['deck.set-card-archived.json', 'confirmed', 'card', 7, null],
		['deck.set-card-done.json', 'confirmed', 'card', 7, null],
		['files.copy.json', 'confirmed', 'file', 105, null],
		['files.create-text.json', 'confirmed', 'file', 103, null],
		['files.edit-backup.json', 'confirmed', 'file', 102, null],
		['activity.files-import-attachment.json', null, 'file', 103, null],
		['files.move.json', 'confirmed', 'file', 102, null],
		['files.docx-replace.json', 'confirmed', 'file', 101, null],
		['files.pptx-replace.json', 'confirmed', 'file', 101, null],
		['files.office-xlsx-set-cells.json', 'confirmed', 'file', 102, null],
		['files.replace-backup.json', 'confirmed', 'file', 102, null],
		['files.replace-base64.json', 'confirmed', 'file', 102, null],
		['activity.files-replace-with-attachment.json', null, 'file', 103, null],
		['files.upload-base64.json', 'confirmed', 'file', 103, null],
		['files.version-restore.json', 'confirmed', 'file', 102, null],
		['forms.add-option.json', 'confirmed', 'form', 1, null],
		['forms.add-question.json', 'confirmed', 'form', 1, null],
		['forms.change-question-type.json', 'confirmed', 'form', 1, null],
		['forms.clone-form.json', 'confirmed', 'form', 2, null],
		['forms.clone-question.json', 'confirmed', 'form', 1, null],
		['forms.configure.json', 'confirmed', 'form', 1, null],
		['forms.create-form.json', 'confirmed', 'form', 71, null],
		['forms.reorder-options.json', 'confirmed', 'form', 1, null],
		['forms.reorder-questions.json', 'confirmed', 'form', 1, null],
		['forms.set-confirmation-email.json', 'confirmed', 'form', 1, null],
		['forms.set-state.json', 'confirmed', 'form', 1, null],
		['forms.update-option.json', 'confirmed', 'form', 1, null],
		['forms.update-question.json', 'confirmed', 'form', 1, null],
		['notes.create-shared-folder.json', 'confirmed', 'note', 106, null],
		['notes.edit-append.json', 'confirmed', 'note', 102, null],
		['notes.move.json', 'confirmed', 'note', 102, null],
		['tables.create-application.json', 'confirmed', 'application', 5, null],
		['activity.tables-create-column.json', null, 'table', 1, null],
		['activity.tables-create-row-in-view.json', null, 'view', 41, null],
		['tables.create-row.json', 'confirmed', 'table', 1, null],
		['activity.tables-create-rows-in-view.json', null, 'view', 41, null],
		['tables.create-rows.json', 'confirmed', 'table', 1, null],
		['activity.tables-create-table.json', null, 'table', 3, null],
		['activity.tables-create-view.json', null, 'view', 3, null],
		['tables.import-file.json', 'confirmed', 'table', 1, null],
		['tables.set-application-items.json', 'confirmed', 'application', 5, null],
		['tables.update-application.json', 'confirmed', 'application', 5, null],
		['activity.tables-update-column.json', null, 'table', 1, null],
		['activity.tables-update-row-in-view.json', null, 'view', 41, null],
		['tables.update-row.json', 'confirmed', 'table', 1, null],
		['activity.tables-update-table.json', null, 'table', 1, null],
		['activity.tables-update-view.json', null, 'view', 2, null],
	];
}
