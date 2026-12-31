/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Register the matrix labels unit on the shared app namespace.
 * @param {object} admin app registry
 * @return {void}
 */
(function (admin) {
	'use strict'

	admin.modules.matrix = admin.modules.matrix || {}
	/** Attach the translated module, operation and level label catalogs to the matrix context.
	 * @param {object} context matrix controls, loaded policy, write locks and rendering dependencies
	 * @return {void}
	 */
	admin.modules.matrix.labels = function (context) {
		/** Module labels.
		 * @return {Object<string, string>} module labels */
		function moduleLabels() {
			return {
				...window.OCA.Mcp.Admin.routineGrants?.moduleLabels(),
				files: t('mcp', 'Files'),
				notes: t('mcp', 'Notes'),
				deck: t('mcp', 'Deck'),
				calendar: t('mcp', 'Calendar'),
				contacts: t('mcp', 'Contacts'),
				tasks: t('mcp', 'Tasks'),
				talk: t('mcp', 'Talk'),
				people: t('mcp', 'People'),
				logs: t('mcp', 'Server log'),
				mail: t('mcp', 'Mail'),
				tables: t('mcp', 'Tables'), forms: t('mcp', 'Forms'), polls: t('mcp', 'Polls'),
				collectives: t('mcp', 'Collectives'),
				news: t('mcp', 'News'),
			}
		}

		/** Operation labels.
		 * @param {string} [module] module whose operation labels are shown
		 * @return {Object<string, string>} operation labels */
		function operationLabels(module) {
			return {
				...window.OCA.Mcp.Admin.pollsGrants?.operationLabels(),
				...window.OCA.Mcp.Admin.routineGrants?.operationLabels(),
				...window.OCA.Mcp.Admin.mailGrants?.operationLabels(),
				read: t('mcp', 'read'),
				schema: t('mcp', 'schema'), apps: t('mcp', 'manage Tables applications'), results: t('mcp', 'results'),
				settings: t('mcp', 'manage form settings'),
				'collective.create': t('mcp', 'create collectives'),
				members: t('mcp', 'manage members'),
				edit: t('mcp', 'edit'),
				create: t('mcp', 'create'),
				move: t('mcp', 'move'), move_across: t('mcp', 'move across storages'),
				delete: t('mcp', 'delete'), import_file: t('mcp', 'add rows from files'),
				restore: t('mcp', 'restore'),
				transfer: t('mcp', 'transfer'),
				external_guests: t('mcp', 'external calendar guests'),
				'file.initialize': t('mcp', 'file conversations'),
				'comments.read': t('mcp', 'read card comments'),
				'comments.write': t('mcp', 'post, edit and delete your own card comments'),
				reply: t('mcp', 'reply'),
				attach: t('mcp', 'attach'),
				quote: t('mcp', 'quote'),
				share: module === 'deck' ? t('mcp', 'manage Deck board access') : t('mcp', 'share'),
				link: t('mcp', 'link'),
				boards: t('mcp', 'edit Deck boards and lists'),
				flags: t('mcp', 'flags'),
				draft: t('mcp', 'draft'),
				send: t('mcp', 'send'),
			}
		}

		/**
		 * What each operation lets the AI do, shown as the column tooltip.
		 * @param {string} module module id
		 * @param {string} operation operation id
		 * @return {string} description
		 */
		function operationHint(module, operation) {
			if (module === 'deck' && operation === 'boards') {
				return t('mcp', 'Edit Deck board names and colors, archive or reactivate boards, and rename or reorder lists after confirmation; starts off')
			}
			if (module === 'deck' && operation === 'share') {
				return t('mcp', 'Add members, change permissions or remove access from Deck boards after confirmation; starts off')
			}
			const routineHint = window.OCA.Mcp.Admin.routineGrants?.operationHint(module, operation)
			if (routineHint) return routineHint
			if (module === 'talk' && operation === 'create') {
				return t('mcp', 'Open new conversations, which invites people')
			}
			if (module === 'talk' && operation === 'file.initialize') {
				return t('mcp', 'Start the Talk conversation of a shared file and join it, after a plan the user confirms; also needs Files read; starts off')
			}
			if (module === 'files' && operation === 'create') {
				return t('mcp', 'Create folders, copies and new files')
			}
			if (module === 'logs' && operation === 'read') {
				return t('mcp', 'Read and analyze the server log; starts off')
			}
			if (module === 'news' && operation === 'read') {
				return t('mcp', 'List subscribed feeds, filter articles, and read articles as untrusted plain text; starts off')
			}
			if (module === 'collectives' && operation === 'collective.create') {
				return t('mcp', 'Create new collectives, each with its own new team owned by the user; starts off')
			}
			if (module === 'collectives' && operation === 'members') {
				return t('mcp', 'List the members of collectives and, as their admin, add, remove or change the level of members; starts off')
			}
			if (module === 'calendar' && operation === 'transfer') {
				return t('mcp', 'Move an event to another person’s calendar')
			}
			if (module === 'calendar' && operation === 'external_guests') {
				return t('mcp', 'Invite external email guests through native scheduling after a confirmed plan; also needs create or edit; starts off')
			}
			if (module === 'calendar' && operation === 'read') {
				return t('mcp', 'Read calendars within scope, including read-only subscriptions with untrusted third-party data')
			}
			if (module === 'calendar' && operation === 'create') {
				return t('mcp', 'Create events and recurring series after a confirmed plan')
			}
			if (module === 'calendar' && operation === 'edit') {
				return t('mcp', 'Edit events, series and individual occurrences after a confirmed plan. Splitting a series also needs create')
			}
			if (module === 'calendar' && operation === 'delete') {
				return t('mcp', 'Delete events or series, or cancel one occurrence, after a confirmed plan')
			}
			if (module === 'files' && operation === 'favorites') {
				return t('mcp', 'Change the user’s own favorite files and folders after a confirmed plan, including read-only received shares; starts off')
			}
			if (module === 'files' && operation === 'move_across') {
				return t('mcp', 'Move files between storages after a confirmed plan. Supports personal and Team folders and requires move. The source may be removed without trash recovery. Included in the “Full” and “Edit and Move Across Storages” levels. Off by default.')
			}
			if (module === 'forms' && operation === 'edit') {
				return t('mcp', 'Change existing forms, including adding, reordering and deleting questions and options and changing a question type (not available in every Forms version)')
			}
			if (module === 'forms' && operation === 'delete') {
				return t('mcp', 'Permanently delete closed or archived forms with no responses or linked items in Files.')
			}
			if (module === 'forms' && operation === 'link') {
				return t('mcp', 'Create or revoke public response links on forms you own. Anyone with an active address can respond. Off by default.')
			}
			if (module === 'forms' && operation === 'share') {
				return t('mcp', 'List or manage user, group and Team shares and instance access on forms you own. Off by default.')
			}
			if (module === 'forms' && operation === 'settings') {
				return t('mcp', 'Change form settings, open, close, archive or reactivate forms, and configure confirmation emails after a confirmed plan. Off by default.')
			}
			if (module === 'tables' && operation === 'apps') {
				return t('mcp', 'Create and update Tables applications and their items after a confirmed plan. Off by default.')
			}
			if (module === 'tables' && operation === 'delete') {
				return t('mcp', 'Delete one row or one view for good after a confirmed plan; Tables has no trash. Off by default.')
			}
			if (module === 'tables' && operation === 'import_file') {
				return t('mcp', 'Add the rows of a CSV or XLSX file from Files to a table after a confirmed plan. Also needs permission to read files. Off by default.')
			}
			const mailHint = window.OCA.Mcp.Admin.pollsGrants?.operationHint(module, operation) || (window.OCA.Mcp.Admin.mailGrants ? window.OCA.Mcp.Admin.mailGrants.operationHint(module, operation) : null)
			if (mailHint) return mailHint
			const hints = {
				read: t('mcp', 'List, search and read'),
				results: t('mcp', 'Reserved for reading responses allowed by native Forms permissions; starts off'),
				edit: t('mcp', 'Change existing items'),
				create: t('mcp', 'Create new items'),
				move: t('mcp', 'Move or rename items'),
				delete: t('mcp', 'Delete items'),
				restore: t('mcp', 'Restore a file to a stored version'),
				reply: t('mcp', 'Send messages and replies'),
				attach: t('mcp', 'Share a file into a conversation'),
				quote: t('mcp', 'Quote part of a file in a message'),
				share: module === 'files' ? t('mcp', 'Share own files with people and groups') : '',
				link: t('mcp', 'Create public links to own files'),
			}
			return hints[operation] || ''
		}

		/** Names of the access levels of src/admin/admin-levels.js.
		 * @return {Object<string, string>} names of the access levels of src/admin/admin-levels.js */
		function levelLabels() {
			return window.OCA.Mcp.Admin.levelLabels()
		}

		Object.assign(context, { levelLabels, moduleLabels, operationHint, operationLabels })
	}
})((globalThis.window || globalThis).OCA.Mcp.Admin)
