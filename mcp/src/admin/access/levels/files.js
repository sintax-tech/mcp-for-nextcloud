/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * Access levels of Files: Edit adds editing, creating, moving and restoring to Read. The next level adds cross-storage
 * moves. Full adds sharing, links, deleting, tags, comments, personal favorites and Office editing to Edit.
 * Importing chat attachments (import_url) is outside every level: no preset grants it, it is allowed operation by operation only.
 * Registered in window.OCA.Mcp.Admin.levelCatalog, which src/admin/admin-levels.js reads; see that file for how tiers make levels.
 */
(function (root) {
	'use strict'

	const catalog = root.OCA.Mcp.Admin.levelCatalog = root.OCA.Mcp.Admin.levelCatalog || { tiers: {}, tierNames: {} }
	catalog.tiers.files = [['read'], ['edit', 'create', 'move', 'restore'], ['move_across'], ['share', 'link', 'delete', 'tags', 'comments', 'favorites', 'office_edit']]
	catalog.tierNames.files = ['read', 'edit', 'edit_move_across', 'full']
	catalog.tierExclusions ??= {}
	catalog.tierExclusions.files = { full: ['move_across'] }
	catalog.manualOperations = { ...catalog.manualOperations, files: ['import_url'] }
})(typeof window !== 'undefined' ? window : globalThis)
