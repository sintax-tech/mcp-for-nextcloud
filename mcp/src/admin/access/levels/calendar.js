/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * Access levels of Calendar: Read, then Edit adds creating, editing and moving, then Full adds deleting, transferring, availability checks
 * and recurring series. A group saved before an operation existed keeps it denied until the admin chooses a level again.
 * Registered in window.OCA.Mcp.Admin.levelCatalog, which src/admin/admin-levels.js reads; see that file for how tiers make levels.
 */
(function (root) {
	'use strict'

	const catalog = root.OCA.Mcp.Admin.levelCatalog = root.OCA.Mcp.Admin.levelCatalog || { tiers: {}, tierNames: {} }
	catalog.tiers.calendar = [['read'], ['create', 'edit', 'move'], ['delete', 'transfer', 'availability', 'recurrence', 'occurrence.edit', 'occurrence.delete', 'series.split'], ['subscriptions'], ['external_guests']]
	catalog.tierNames.calendar = ['read', 'edit', 'full', 'subscriptions', 'external_guests']
})(typeof window !== 'undefined' ? window : globalThis)
