/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
;(function () {
	'use strict'

	const dictionary = JSON.parse(document.getElementById('mcp-translations').textContent)
	const branding = JSON.parse(document.getElementById('mcp-branding').textContent)
	const button = document.getElementById('mcp-status-check')
	const status = document.getElementById('mcp-status-text')
	const states = document.getElementById('mcp-status-states').content
	let state = 'pending'
	let canCheck = false
	let translate = (text) => text

	/** @param {'pending'|'available'|'unavailable'} next state represented in the live region */
	function render(next) {
		state = next
		status.textContent = translate(states.querySelector('[data-state="' + state + '"]').dataset.i18n)
		button.disabled = state === 'pending' || !canCheck
	}

	/** @param {object} result diagnostic tool result from the host */
	function showResult(result) {
		const available = !result?.isError && result?.content?.some?.(
			(item) => item?.type === 'text' && item.text === 'MCP endpoint available',
		)
		render(available ? 'available' : 'unavailable')
	}

	const bridge = createMcpAppBridge({
		name: 'MCP for Cloud connection status',
		version: '1',
		tools: ['mcp_status'],
		onContext(context) {
			translate = applyMcpAppContext(context, dictionary)
			applyMcpBranding(branding)
			render(state)
		},
		onResult: showResult,
	})

	applyMcpBranding(branding)
	bridge.connect().then((capabilities) => {
		canCheck = !!capabilities?.serverTools
		render(state)
	}).catch(() => render('unavailable'))

	button.addEventListener('click', async () => {
		if (button.disabled) return
		render('pending')
		try {
			showResult(await bridge.callTool('mcp_status'))
		} catch {
			render('unavailable')
		}
	})
})()
