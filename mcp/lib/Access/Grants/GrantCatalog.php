<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants;

/** Declares the ordered grant operations without changing their policy defaults. */
final class GrantCatalog {
	/** @var list<string> Every Files operation, in matrix order, also granted by the Full preset. */
	public const FILES_FULL = self::CATALOG['files'];

	/** @var array<string,list<string>> operations an administrator can grant per module */
	public const CATALOG = [
		// 'restore' rolls a file back to a stored version and 'create' adds a folder, a copy or a new file;
		// like every operation but read, both start denied. 'share' shares an own file with a person or a
		// group and 'link' creates a public link; they are separate so an admin can allow one without the
		// other, and removing a share asks for the operation of its type. Listing shares stays a 'read'.
		// Crossing storage boundaries also requires move. Full and Edit and Move Across Storages grant it.
		// 'office_edit' (1.6.0) edits text, cells and slide text inside DOCX, XLSX and PPTX on the server, together with 'edit';
		// it starts denied by default and Full grants it.
		// 'import_url' (1.6.0) downloads one file a chat client uploaded, from an origin the administrator allowed, into a new
		// file (with 'create') or over an existing one (with 'edit'). It starts denied by default and Full grants it.
		'files' => ['read', 'edit', 'create', 'move', 'move_across', 'restore', 'delete', 'share', 'link', 'tags', 'comments', 'favorites', 'office_edit', 'import_url'],
		'notes' => ['read', 'create', 'edit', 'move', 'delete'],
		'deck' => ['read', 'create', 'edit', 'move', 'delete', 'labels', 'comments.read', 'comments.write', 'share', 'boards'],
		'contacts' => ['read', 'create', 'edit', 'delete'],
		'tasks' => ['read', 'create', 'edit', 'delete'],
		// 1.6.0 (#74): the base operations cover recurring events, so the list is about what the AI may do, not how.
		// 'read' includes subscribed calendars (read-only, untrusted third-party data, inside the resource scope);
		// 'create' and 'edit' include recurring series, 'edit' single occurrences and splitting a series (with 'create'),
		// 'delete' cancelling single occurrences. Every write still answers with a plan first. The 1.5.0 operations
		// recurrence, subscriptions, occurrence.edit, occurrence.delete and series.split were folded once on upgrade
		// (Access\Grants\Migration\CalendarGrantFold), and every policy that changed is listed for the admin to review.
		'calendar' => ['read', 'create', 'edit', 'move', 'delete', 'transfer', 'availability', 'external_guests'],
		// 'create' is what talk_create_group asks for: opening a conversation invites people, so it is denied by
		// default like every other operation that is not a read.
		// Account search; read only, so the model can find who to invite or message.
		'people' => ['read'],
		// 'file.initialize' (1.5.0) is one literal operation: starting, and joining, the Talk conversation of a file the user
		// reaches through Files. It starts denied in every installation, upgrade, group and level, and 'create' never implies it.
		'talk' => ['read', 'reply', 'attach', 'quote', 'create', 'file.initialize'],
		// Reading the server log; read only, and a read that starts denied (see DENIED_READS).
		'logs' => ['read'],
		// Mail read covers the mailbox and its messages. Tags are an independent opt-in, outside the cumulative levels.
		'mail' => ['read', 'read_attachments', 'save_attachments', 'flags', 'move', 'draft', 'send', 'tags'],
		// Nextcloud Tables: 'read' lists the tables, views, columns and rows the user can open; 'create' adds one row and
		// 'edit' changes cells of one row. 'schema' manages structure and 'share' manages access. 'delete' (1.8.0) removes one
		// row or one view for good, since Tables has no trash. 'import_file' (1.8.0) adds the rows of a file from Files, which it also needs files.read for;
		// these seven writes start denied.
		'tables' => ['read', 'create', 'edit', 'schema', 'share', 'delete', 'apps', 'import_file'],
		'forms' => ['read', 'results', 'create', 'edit', 'settings', 'share', 'link', 'delete'],
		// 'options.remove' is one literal operation, independent of 'options'; all new writes start denied.
		'polls' => ['read', 'results', 'links', 'create', 'configure', 'options', 'options.remove', 'share', 'invite'],
		// Collectives (#22): 'read' lists collectives and pages, reads and searches them; on by default like every read.
		// 'create' adds an empty page, 'edit' changes the Markdown of one and 'move' moves or renames one inside its
		// collective, through Collectives; all three start denied. Deleting pages is not offered. 'collective.create' is
		// one literal operation, not 'create' of pages: it creates a new collective with its own new team, and starts denied.
		// 'members' lists the members of a collective and adds, removes or changes the level of one; it starts denied.
		'collectives' => ['read', 'create', 'edit', 'move', 'collective.create', 'members'],
		// Sensitive routine reads and all new writes are opt-in (1.4.0).
		'activity' => ['read'],
		// 'send' (1.6.0) sends one notification to the user's own account only; it starts denied in every installation,
		// upgrade, group and level, and 'dismiss' never implies it.
		'notifications' => ['read', 'dismiss', 'send'],
		'availability' => ['read', 'absence'],
		'status' => ['read', 'edit'],
		// Nextcloud News (#62): read-only access to untrusted third-party feeds; starts denied.
		'news' => ['read'],
		'routines' => ['prepare', 'meeting', 'mailtask'],
	];

	/** Prevents instantiation of the immutable catalog. */
	private function __construct() {
	}
}
