/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
(function (admin) {
	'use strict'

	/** Save the switch that shows MCP writes in Activity, restoring the visible value if the save fails.
	 * @param {object} context admin request and notification functions
	 */
	admin.modules.attachWriteActivity = function (context) {
		const box = document.getElementById('mcp-write-activity')
		const status = document.getElementById('mcp-write-activity-status')
		if (!box || !status) return

		box.addEventListener('change', async () => {
			const enabled = box.checked
			box.disabled = true
			try {
				const result = await context.api('PUT', '/api/write-activity', { enabled })
				box.checked = result.enabled
				status.textContent = t('mcp', 'Saved')
				context.flash(status, true)
			} catch {
				box.checked = !enabled
				status.textContent = t('mcp', 'Not saved')
				context.flash(status, false)
			} finally {
				box.disabled = false
			}
		})
	}
})((globalThis.window || globalThis).OCA.Mcp.Admin)
