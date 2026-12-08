/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * Access levels of Files: Read, then Edit adds editing, creating, moving and restoring, then Full adds sharing, links, deleting, tags, comments, personal favorites and editing Office documents. A separate final level adds cross-storage moves.
 * Registered in window.OCA.Mcp.Admin.levelCatalog, which src/admin/admin-levels.js reads; see that file for how tiers make levels.
 */
(function (root) {
	'use strict'

	const catalog = root.OCA.Mcp.Admin.levelCatalog = root.OCA.Mcp.Admin.levelCatalog || { tiers: {}, tierNames: {} }
	catalog.tiers.files = [['read'], ['edit', 'create', 'move', 'restore'], ['share', 'link', 'delete', 'tags', 'comments', 'favorites', 'office_edit'], ['move_across']]
	catalog.tierNames.files = ['read', 'edit', 'full', 'move_across']
})(typeof window !== 'undefined' ? window : globalThis)
