/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
(function (admin) {
	'use strict'

	/** Manage independent, immediately revocable policy rows in the Access panel.
	 * @param {object} context admin request functions
	 */
	admin.modules.attachConfirmationPolicies = async function (context) {
		const form = document.getElementById('mcp-confirmation-policy-form')
		if (!form) return
		const list = document.getElementById('mcp-confirmation-policy-list')
		const status = document.getElementById('mcp-confirmation-policy-status')
		const destination = document.getElementById('mcp-confirmation-destination')
		const limits = document.getElementById('mcp-confirmation-limits')
		const { operation, users, groups, folder, maxBytes, extensions } = form.elements
		const endpoint = '/api/confirmation-policies'
		const submit = form.querySelector('button[type="submit"]')
		const split = (input) => input.value.split(',').map(value => value.trim()).filter(Boolean)

		const updateFields = () => {
			destination.hidden = operation.value === 'notifications_send'
			limits.hidden = operation.value !== 'files_create'
			folder.disabled = destination.hidden
			folder.required = !destination.hidden
			maxBytes.disabled = limits.hidden
			maxBytes.required = !limits.hidden
			extensions.disabled = limits.hidden
		}
		operation.addEventListener('change', updateFields)
		updateFields()

		function addRow(id, policy) {
			const row = document.createElement('li')
			const details = document.createElement('span')
			const selected = Array.from(operation.options).find(option => option.value === policy?.operation)
			const title = selected?.textContent ?? t('mcp', 'Invalid confirmation policy')
			const values = [title, id]
			if (policy?.users.length) values.push(t('mcp', 'Users') + ' — ' + policy.users.join(', '))
			if (policy?.groups.length) values.push(t('mcp', 'Groups') + ' — ' + policy.groups.join(', '))
			if (policy?.folder) values.push(t('mcp', 'Folder') + ' — ' + policy.folder)
			if (policy?.maxBytes) values.push(t('mcp', 'Maximum file size (bytes)') + ' — ' + policy.maxBytes)
			if (policy?.extensions.length) values.push(t('mcp', 'Extensions') + ' — ' + policy.extensions.join(', '))
			details.textContent = values.join(' · ') + ' '
			const revoke = document.createElement('button')
			revoke.type = 'button'
			revoke.textContent = t('mcp', 'Revoke')
			revoke.setAttribute('aria-label', revoke.textContent + ' ' + title + ' ' + id)
			revoke.addEventListener('click', async () => {
				revoke.disabled = true
				try {
					await context.api('DELETE', endpoint + '/' + encodeURIComponent(id))
					row.remove()
					status.textContent = t('mcp', 'Policy revoked.')
					operation.focus()
				} catch {
					revoke.disabled = false
					status.textContent = t('mcp', 'Not saved')
				}
			})
			row.append(details, revoke)
			list.append(row)
		}

		form.addEventListener('submit', async (event) => {
			event.preventDefault()
			const body = { operation: operation.value, users: split(users), groups: split(groups),
				folder: folder.value, maxBytes: Number(maxBytes.value), extensions: split(extensions).map(value => value.toLowerCase()) }
			if (!body.users.length && !body.groups.length) {
				status.textContent = t('mcp', 'Enter at least one user or group ID.')
				users.focus()
				return
			}
			submit.disabled = true
			try {
				const result = await context.api('POST', endpoint, body)
				addRow(result.id, result.policy)
				form.reset()
				updateFields()
				status.textContent = t('mcp', 'Saved')
			} catch {
				status.textContent = t('mcp', 'Not saved')
			} finally {
				submit.disabled = false
			}
		})

		submit.disabled = true
		try {
			const { policies } = await context.api('GET', endpoint)
			Object.entries(policies).forEach(([id, policy]) => addRow(id, policy))
		} catch {
			status.textContent = t('mcp', 'Could not load confirmation policies.')
		} finally {
			submit.disabled = false
		}
	}
})((globalThis.window || globalThis).OCA.Mcp.Admin)
