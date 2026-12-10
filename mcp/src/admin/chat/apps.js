/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
(function (admin) {
	'use strict'

	/** Save the switch in the admin Overview, restoring the visible value if the save fails.
	 * @param {object} context admin request and notification functions
	 */
	admin.modules.attachChatApps = function (context) {
		const box = document.getElementById('mcp-chat-apps')
		const status = document.getElementById('mcp-chat-apps-status')
		if (!box || !status) return

		box.addEventListener('change', async () => {
			const enabled = box.checked
			box.disabled = true
			try {
				const result = await context.api('PUT', '/api/chat-apps', { enabled })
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
