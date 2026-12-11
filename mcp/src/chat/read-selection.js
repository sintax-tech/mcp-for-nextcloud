/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Send a person's choice visibly when supported; preserve the same selection on the context fallback. */
async function shareMcpReadChoice(bridge, canMessage, isCurrent, message, structuredContent) {
	if (canMessage) {
		try {
			const response = await bridge.sendMessage([{ type: 'text', text: message }])
			if (!response?.isError) return 'Sent to chat'
		} catch {
			// A host can refuse a message despite advertising text support.
		}
	}
	if (!isCurrent()) return ''
	const response = await bridge.updateModelContext({ structuredContent })
	if (response?.isError) throw new Error('Selection rejected')
	return 'Selection added to context'
}

/** Read one successful result, using its admitted text only for tools without a view. */
function mcpReadObject(result, key) {
	if (result?.isError) throw new Error('Read rejected')
	const value = key ? result?.structuredContent?.[key] : JSON.parse(result?.content?.[0]?.text ?? 'null')
	if (!value || typeof value !== 'object' || Array.isArray(value)) throw new Error('Invalid read result')
	return value
}

/** Create a plain text element for a native value. */
function mcpReadNode(tag, text, className = '') {
	const element = document.createElement(tag)
	element.textContent = text
	if (className) element.className = className
	return element
}

/** Accept only the hex formats used by Calendar and Deck, ignoring Calendar's alpha channel. */
function mcpReadColor(value) {
	const color = typeof value === 'string' ? value.trim().replace(/^#/, '') : ''
	return /^(?:[\da-f]{3}|[\da-f]{6}|[\da-f]{8})$/i.test(color) ? '#' + color.slice(0, 6) : null
}

/** Track one operation and ignore its completion if fresh tool results or cancellation replace it. */
function createMcpReadActions(render) {
	let generation = 0
	let state = ''
	let running = false

	return {
		get busy() { return running },
		get status() { return state },
		reset(status = '') {
			generation++
			running = false
			state = status
		},
		async run(work, focus) {
			if (running) return
			const token = ++generation
			const current = () => token === generation
			const origin = document.activeElement?.id
			let restoreFocus = focus
			running = true
			state = 'Loading…'
			render()
			try {
				const next = await work(current)
				if (current()) state = next ?? ''
			} catch {
				restoreFocus = origin
				if (current()) state = 'Could not complete this action.'
			} finally {
				if (current()) {
					running = false
					render(restoreFocus)
				}
			}
		},
	}
}
