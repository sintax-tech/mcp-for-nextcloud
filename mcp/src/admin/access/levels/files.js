/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * Access levels of Files: Edit adds editing, creating, moving and restoring to Read. The next level adds cross-storage
 * moves. Full grants every operation, including sharing, Office editing and chat attachments.
 * Registered in window.OCA.Mcp.Admin.levelCatalog, which src/admin/admin-levels.js reads; see that file for how tiers make levels.
 */
(function (root) {
	'use strict'

	const catalog = root.OCA.Mcp.Admin.levelCatalog = root.OCA.Mcp.Admin.levelCatalog || { tiers: {}, tierNames: {} }
	catalog.tiers.files = [['read'], ['edit', 'create', 'move', 'restore'], ['move_across'], ['share', 'link', 'delete', 'tags', 'comments', 'favorites', 'office_edit', 'import_url']]
	catalog.tierNames.files = ['read', 'edit', 'edit_move_across', 'full']
})(typeof window !== 'undefined' ? window : globalThis)
