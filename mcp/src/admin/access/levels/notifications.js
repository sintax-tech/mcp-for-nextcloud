/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * Explicit opt-in access levels; the highest level includes every operation of this module. Sending to oneself (1.6.0)
 * joins the Full level; a level saved before keeps it denied until the admin chooses a level again.
 */
(function (root) {
	'use strict'

	const catalog = root.OCA.Mcp.Admin.levelCatalog = root.OCA.Mcp.Admin.levelCatalog || { tiers: {}, tierNames: {} }
	catalog.tiers.notifications = [['read'], ['dismiss', 'send']]
})(typeof window !== 'undefined' ? window : globalThis)
