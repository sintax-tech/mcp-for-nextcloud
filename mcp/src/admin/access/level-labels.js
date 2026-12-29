/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Shared names for selectable and derived access levels, translated when requested. */
(function (admin) {
	'use strict'

	/** @return {Object<string, string>} translated names used by every access level presentation */
	admin.levelLabels = function () {
		return {
			...window.OCA.Mcp.Admin.pollsGrants?.levelLabels(),
			prepare: t('mcp', 'Prepare meetings'), none: t('mcp', 'None'),
			read: t('mcp', 'Read'),
			edit: t('mcp', 'Edit'),
			full: t('mcp', 'Full'),
			forms_write: t('mcp', 'Read and write forms'),
			forms_write_results: t('mcp', 'Read responses, write and share forms, delete empty forms, manage public links, close and archive forms, and configure confirmation emails'),
			modify: t('mcp', 'Modify'),
			draft: t('mcp', 'Draft'),
			send: t('mcp', 'Send'),
			custom: t('mcp', 'Custom'),
			unknown: t('mcp', 'Unknown'),
			edit_move_across: t('mcp', 'Edit and Move Across Storages'),
		}
	}
})((globalThis.window || globalThis).OCA.Mcp.Admin)
