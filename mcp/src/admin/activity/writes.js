/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
(function (admin) {
	'use strict'

	/** Save one switch on its own route, restoring the visible value if the save fails.
	 * @param {object} context admin request and notification functions
	 * @param {string} name name of the switch in its route and element IDs
	 */
	function attach(context, name) {
		const box = document.getElementById('mcp-' + name)
		const status = document.getElementById('mcp-' + name + '-status')
		if (!box || !status) return

		box.addEventListener('change', async () => {
			const enabled = box.checked
			box.disabled = true
			try {
				const result = await context.api('PUT', '/api/' + name, { enabled })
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

	/** Attach the switches of what is kept about MCP writes: the Activity of each user and the audit log.
	 * @param {object} context admin request and notification functions
	 */
	admin.modules.attachWriteRecords = function (context) {
		attach(context, 'write-activity')
		attach(context, 'write-audit')
	}
})((globalThis.window || globalThis).OCA.Mcp.Admin)
