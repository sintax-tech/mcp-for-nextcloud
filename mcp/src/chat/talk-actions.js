/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const mcpTalkFeedback = {
	sending: 'Sending…',
	reply: 'Reply request sent to the chat.',
	summarize: 'Summary request sent to the chat.',
	refused: 'The host refused the message. Try again or reply in the chat.',
	uncertain: 'Delivery could not be verified. Check the chat before trying again.',
	expired: 'This view is no longer active. Check the chat.',
}

/** Keep trusted-click chat requests bound to one active result generation and visible conversation. */
function createMcpTalkActions() {
	const seen = new Set()
	let actions = null
	let current = null
	let toolInfo

	function invalidate() {
		actions = null
		if (current) current = { ...current, status: 'expired' }
	}

	return {
		beginResult(data, hasView) {
			const key = JSON.stringify([toolInfo?.id ?? null, toolInfo?.tool?.name ?? null, data])
			const replayed = seen.has(key)
			if (replayed && hasView) return 'ignore'
			seen.add(key)
			actions = replayed ? null : new Map()
			current = null
			return replayed ? 'expired' : 'active'
		},
		bind(token) {
			current = actions?.get(token) ?? { token, status: actions ? 'ready' : 'expired' }
			actions?.set(token, current)
		},
		unbind() {
			current = null
		},
		invalidate,
		context(info) {
			const changed = info?.id !== toolInfo?.id || info?.tool?.name !== toolInfo?.tool?.name
			if (changed) invalidate()
			toolInfo = info
			return changed
		},
		available(translate) {
			return current !== null && mcpTalkSafeToken(current.token, translate)
		},
		get enabled() {
			return current?.status === 'ready' || current?.status === 'refused'
		},
		get feedback() {
			return mcpTalkFeedback[current?.status] ?? ''
		},
		async send(event, kind, bridge, translate, render) {
			if (event?.isTrusted !== true || !this.enabled || !this.available(translate)) return
			const request = current
			const source = actions
			const quoted = translate('“%s”').replace('%s', () => request.token)
			const pattern = translate(kind === 'reply' ? 'Help me reply in Talk conversation %s.' : 'Summarize Talk conversation %s.')
			const text = pattern.replace('%s', () => quoted)
			request.status = 'sending'
			render()
			let status
			try {
				const result = await bridge.sendMessage([{ type: 'text', text }])
				status = result?.isError === true ? 'refused'
					: result && typeof result === 'object' && !Array.isArray(result) ? kind : 'uncertain'
			} catch (error) {
				status = error instanceof McpAppHostRejection ? 'refused' : 'uncertain'
			}
			if (actions !== source) return false
			request.status = status
			if (current === request) {
				render()
				return true
			}
			return false
		},
	}
}

/** Sample at most one conversation preview at a time per iframe, capped at ten rooms per page. */
function createMcpTalkPreviews(bridge, onPreview) {
	let generation = 0
	let queue = []
	let inFlight = false
	let cache = new Map()

	function drain() {
		if (inFlight || queue.length === 0) return
		inFlight = true
		;(async () => {
			try {
				while (queue.length > 0) {
					const gen = generation
					const token = queue.shift()
					if (cache.has(token)) continue
					try {
						const payload = mcpReadObject(await bridge.callTool('talk_read_messages', { conversation_token: token, limit: 1 }))
						// The room detail may have already supplied a preview while this read was pending.
						if (gen !== generation || cache.has(token)) continue
						const latest = Array.isArray(payload.messages) ? payload.messages.at(-1) : null
						if (latest) {
							cache.set(token, latest)
							onPreview()
						}
					} catch {
						// Leave the row readable without a preview when a room cannot be sampled.
					}
				}
			} finally {
				inFlight = false
				if (queue.length > 0) drain()
			}
		})()
	}

	return {
		get(token) { return cache.get(token) },
		remember(token, message) { if (token && message) cache.set(token, message) },
		cancel() {
			generation++
			queue = []
		},
		reset() {
			generation++
			queue = []
			cache = new Map()
		},
		schedule(conversations, canRead) {
			generation++
			queue = []
			if (!canRead || !Array.isArray(conversations) || conversations.length === 0) return
			queue = conversations
				.slice(0, mcpTalkPreviewCap)
				.map((conversation) => conversation?.token)
				.filter((token) => typeof token === 'string' && token !== '' && !cache.has(token))
			drain()
		},
	}
}
