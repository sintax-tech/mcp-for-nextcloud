/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Register the chat attachments unit on the shared app namespace.
 * @param {object} admin app registry
 * @return {void}
 */
(function (admin) {
	'use strict'

	admin.modules.checkout = admin.modules.checkout || {}
	/** Attach the chat attachment settings to the matrix context: switch, allowed origins and limit.
	 * @param {object} context matrix request and notice dependencies
	 * @return {void}
	 */
	admin.modules.checkout.chatAttachments = function (context) {
		/**
		 * Reasons the server transport refuses downloads, as the API names them.
		 * @param {string} code reason code
		 * @return {string} translated sentence
		 */
		function problem(code) {
			return {
				proxy: t('mcp', 'A proxy is configured in config.php, so the downloaded address could not be verified.'),
				diagnostics: t('mcp', 'The diagnostics event log is on in config.php and would record the download link.'),
				profiler: t('mcp', 'The profiler is on in config.php and would record the download link.'),
				curl: t('mcp', 'The PHP cURL extension lacks HTTPS or pinned name resolution.'),
			}[code] || code
		}

		/**
		 * Settings of the overview block, through GET and PUT /apps/mcp/api/chat-attachments.
		 * @return {Promise<void>}
		 */
		async function initChatAttachments() {
			const enabled = document.getElementById('mcp-chat-attachments-enabled')
			const hosts = document.getElementById('mcp-chat-attachments-hosts')
			const limit = document.getElementById('mcp-chat-attachments-limit')
			const save = document.getElementById('mcp-chat-attachments-save')
			const status = document.getElementById('mcp-chat-attachments-status')
			const info = document.getElementById('mcp-chat-attachments-info')
			if (!enabled || !hosts || !limit || !save || !status || !info) {
				return
			}

			/** Show the stored settings and whether the server can download now.
			 * @param {object} data settings returned by the API
			 * @return {void}
			 */
			function show(data) {
				enabled.checked = data.enabled === true
				hosts.value = (data.hosts || []).join('\n')
				limit.value = String(data.mib)
				limit.max = String(data.maxMib)
				const lines = [
					t('mcp', 'Default origin: {hosts}. Only exact host names over HTTPS; no wildcard, address or port.', { hosts: (data.defaultHosts || []).join(', ') }),
					t('mcp', 'Downloads get 10 seconds plus one second per MiB of the configured limit, within 120 to 540 seconds. Transfers below 1 KiB/s for 20 seconds time out.'),
				]
				const problems = data.problems || []
				const blocking = problems.filter(code => code !== 'file-locking-disabled')
				if (blocking.length > 0) {
					lines.push(t('mcp', 'Unavailable on this server now:') + ' ' + blocking.map(problem).join(' '))
				} else if (!data.enabled) {
					lines.push(t('mcp', 'Off: the attachment tools are hidden from every user.'))
				}
				if (problems.includes('file-locking-disabled')) {
					lines.push(t('mcp', 'Protection against concurrent file creation is reduced because Nextcloud file locking is disabled.'))
				}
				info.textContent = lines.join(' ')
			}

			try {
				show(await context.api('GET', '/api/chat-attachments'))
			} catch (e) {
				info.textContent = t('mcp', 'Could not load the chat attachment settings.')
				return
			}

			save.addEventListener('click', async () => {
				const value = Number(limit.value)
				const list = hosts.value.split('\n').map((line) => line.trim().toLowerCase()).filter((line) => line !== '')
				if (!Number.isInteger(value) || value < 1 || value > Number(limit.max)) {
					status.textContent = t('mcp', 'Enter a whole number of MiB, from 1 to {max}.', { max: limit.max })
					context.flash(status, false)
					return
				}
				save.disabled = true
				try {
					show(await context.api('PUT', '/api/chat-attachments', { enabled: enabled.checked, hosts: list, mib: value }))
					status.textContent = t('mcp', 'Saved')
					context.flash(status, true)
				} catch (e) {
					status.textContent = t('mcp', 'Not saved')
					context.flash(status, false)
					context.notifyError(t('mcp', 'Could not save the chat attachment settings. Check that every origin is an exact host name.'))
				} finally {
					save.disabled = false
				}
			})
		}

		Object.assign(context, { initChatAttachments })
	}
})((globalThis.window || globalThis).OCA.Mcp.Admin)
