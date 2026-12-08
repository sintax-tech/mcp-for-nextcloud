/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * Access levels of Files: Read, then Edit adds editing, creating, moving and restoring, then Edit and moving across storages adds cross-storage moves, then Full adds sharing, links, deleting, tags, comments and personal favorites.
 * Registered in window.OCA.Mcp.Admin.levelCatalog, which src/admin/admin-levels.js reads; see that file for how tiers make levels.
 */
(function (root) {
	'use strict'

	const catalog = root.OCA.Mcp.Admin.levelCatalog = root.OCA.Mcp.Admin.levelCatalog || { tiers: {}, tierNames: {} }
	catalog.tiers.files = [['read'], ['edit', 'create', 'move', 'restore'], ['move_across'], ['share', 'link', 'delete', 'tags', 'comments', 'favorites']]
	catalog.tierNames.files = ['read', 'edit', 'move_across', 'full']
})(typeof window !== 'undefined' ? window : globalThis)
