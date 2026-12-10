/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * Calendar levels: Read includes subscriptions, Edit includes recurring series, and Full adds deletion, transfer and availability. External guests are set in the matrix. A group saved before an operation existed keeps it denied until the admin chooses a level again.
 * Registered in window.OCA.Mcp.Admin.levelCatalog, which src/admin/admin-levels.js reads; see that file for how tiers make levels.
 */
(function (root) {
	'use strict'

	const catalog = root.OCA.Mcp.Admin.levelCatalog = root.OCA.Mcp.Admin.levelCatalog || { tiers: {}, tierNames: {} }
	catalog.tiers.calendar = [['read'], ['create', 'edit', 'move'], ['delete', 'transfer', 'availability']]
	catalog.manualOperations = { ...catalog.manualOperations, calendar: ['external_guests'] }
})(typeof window !== 'undefined' ? window : globalThis)
