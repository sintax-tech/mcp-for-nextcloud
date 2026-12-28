/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Register the checkout upload limit unit on the shared app namespace.
 * @param {object} admin app registry
 * @return {void}
 */
(function (admin) {
	'use strict'

	admin.modules.checkout = admin.modules.checkout || {}
	/** Attach upload limit loading, display and persistence to the matrix context.
	 * @param {object} context matrix request and revision dependencies for the upload limit
	 * @return {void}
	 */
	admin.modules.checkout.uploadLimit = function (context) {
		/**
		 * Checkout upload limit of the status block, in whole MiB, through GET and PUT /apps/mcp/api/checkout-limit.
		 * Next to it: the effective limit and PHP's post_max_size ceiling. The same card and endpoint hold the limit of a
		 * file sent or returned inside a call, in whole KiB.
		 * @return {Promise<void>}
		 */
		async function initCheckoutLimit() {
			const input = document.getElementById('mcp-checkout-limit')
			const save = document.getElementById('mcp-checkout-limit-save')
			const status = document.getElementById('mcp-checkout-limit-status')
			const info = document.getElementById('mcp-checkout-limit-info')
			const inlineInput = document.getElementById('mcp-inline-limit')
			const inlineSave = document.getElementById('mcp-inline-limit-save')
			const inlineStatus = document.getElementById('mcp-inline-limit-status')
			const inlineInfo = document.getElementById('mcp-inline-limit-info')
			let inlineMax = 0
			const mib = (bytes) => Math.round(bytes / 1048576 * 10) / 10

			/** Display the configured, effective and PHP upload limits in MiB, rounding the editable value up.
			 * @param {object} data limit returned by the API, in bytes
			 * @return {void}
			 */
			function show(data) {
				// Round up and never show 0: a stored value below 1 MiB would fail the field's own min of 1 on the next save.
				input.value = String(Math.max(1, Math.ceil(data.configuredBytes / 1048576)))
				const effective = t('mcp', 'Effective limit: {size} MiB.', { size: mib(data.effectiveBytes) })
				const php = data.phpBytes > 0
					? t('mcp', 'PHP allows up to {size} MiB (post_max_size).', { size: mib(data.phpBytes) })
					: t('mcp', 'PHP sets no request size limit.')
				info.textContent = effective + ' ' + php
				inlineMax = Math.floor(data.inlineMaxBytes / 1024)
				inlineInput.value = String(Math.max(1, Math.ceil(data.inlineConfiguredBytes / 1024)))
				inlineInfo.textContent = t('mcp', 'For files sent or returned inside a call, without a link. Effective limit: {size} KiB, never above the checkout limit.', { size: Math.floor(data.inlineEffectiveBytes / 1024) })
			}

			/** Save one limit of the card and show the limits the server answers.
			 * @param {HTMLButtonElement} button save button, disabled meanwhile
			 * @param {HTMLElement} target status next to the button
			 * @param {object} body request body with the changed limit
			 * @param {string} failure notification when the request fails
			 * @return {Promise<void>}
			 */
			async function persist(button, target, body, failure) {
				button.disabled = true
				try {
					show(await context.api('PUT', '/api/checkout-limit', body))
					target.textContent = t('mcp', 'Saved')
					context.flash(target, true)
				} catch (e) {
					target.textContent = t('mcp', 'Not saved')
					context.flash(target, false)
					context.notifyError(failure)
				} finally {
					button.disabled = false
				}
			}

			try {
				show(await context.api('GET', '/api/checkout-limit'))
			} catch (e) {
				info.textContent = t('mcp', 'Could not load the checkout upload limit.')
				return
			}

			save.addEventListener('click', async () => {
				const value = Number(input.value)
				if (!Number.isInteger(value) || value < 1) {
					status.textContent = t('mcp', 'Enter a whole number of MiB, at least 1.')
					context.flash(status, false)
					return
				}
				await persist(save, status, { mib: value }, t('mcp', 'Could not save the checkout upload limit.'))
			})

			inlineSave.addEventListener('click', async () => {
				const value = Number(inlineInput.value)
				if (!Number.isInteger(value) || value < 1 || value > inlineMax) {
					inlineStatus.textContent = t('mcp', 'Enter a whole number of KiB, from 1 to {max}.', { max: inlineMax })
					context.flash(inlineStatus, false)
					return
				}
				await persist(inlineSave, inlineStatus, { inlineKib: value }, t('mcp', 'Could not save the file size limit inside a call.'))
			})
		}

		Object.assign(context, { initCheckoutLimit })
	}
})((globalThis.window || globalThis).OCA.Mcp.Admin)
