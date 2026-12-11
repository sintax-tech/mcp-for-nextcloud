/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const mcpPlanInlineMarkup = /\\[\s\S]|`([^`]+)`|\*\*((?:\\[\s\S]|[^*\\])+?)\*\*|\*((?:\\[\s\S]|[^*\\])+?)\*/gu

/** Return the action and targets already identifiable in the rendered plan. */
function mcpPlanReplyFields(card, readable) {
	const action = readable(card.title).trim()
	if (!action || card.omittedRows > 0) return null
	const targets = []
	for (const row of card.rows) {
		if (row.kind !== 'target') continue
		const line = typeof row.text === 'string' ? row.text : ''
		if (!line || line.includes('…')) return null
		const values = Array.from(line.matchAll(mcpPlanInlineMarkup), (match) => {
			const value = match[1] ?? match[2] ?? match[3]
			return value === undefined ? '' : readable(match[0]).trim()
		}).filter(Boolean)
		if (values.length === 0) return null
		targets.push(...values)
	}
	const values = [action, ...targets]
	if (targets.length === 0 || values.join(' ').length > 500
		|| values.some((value) => /[\p{Cc}\p{Bidi_Control}]/u.test(value))) return null
	return { action, targets: [...new Set(targets)] }
}

/** Keep a response bound to the latest eligible result delivered to this iframe. */
function createMcpPlanReply() {
	const seen = new Set()
	let current
	let toolInfo

	function invalidate() {
		if (current) current = { ...current, status: 'expired' }
	}

	return {
		get available() { return current?.fields != null },
		get enabled() { return current?.status === 'ready' || current?.status === 'refused' },
		get status() { return current?.status ?? '' },
		invalidate,
		context(info) {
			if (info?.id !== toolInfo?.id || info?.tool?.name !== toolInfo?.tool?.name) invalidate()
			toolInfo = info
		},
		result(result, card, readable) {
			if (card.mode !== 'plan') {
				invalidate()
				return true
			}
			const tool = result.tool
			const toolName = toolInfo?.tool?.name
			const fields = result.requiresConfirmation === false || (toolName && tool && toolName !== tool)
				? null : mcpPlanReplyFields(card, readable)
			const state = result.plan_state
			const key = typeof state === 'string' && /^[0-9a-f]{64}$/.test(state)
				? state : JSON.stringify([tool ?? toolName, card.title, card.rows])
			if (current?.key === key && current.callId === toolInfo?.id) return false
			if (seen.has(key) && current?.status !== 'expired') return false
			current = { key, callId: toolInfo?.id, fields, status: seen.has(key) ? 'expired' : 'ready' }
			seen.add(key)
			return true
		},
		async send(event, choice, bridge, translate, locale, render) {
			if (event?.isTrusted !== true || !this.enabled || !current.fields) return
			const request = current
			const { action, targets } = request.fields
			const target = new Intl.ListFormat(locale).format(targets)
			const pattern = translate(choice === 'confirmed' ? 'Confirm: %1$s for %2$s' : 'Cancel: %1$s for %2$s')
			const text = pattern.replace(/%([12])\$s/g, (_, index) => index === '1' ? action : target)
			request.status = 'sending'
			render()
			let status
			try {
				const result = await bridge.sendMessage([{ type: 'text', text }])
				status = result?.isError === true ? 'refused'
					: result && typeof result === 'object' && !Array.isArray(result) ? choice : 'uncertain'
			} catch (error) {
				status = error instanceof McpAppHostRejection ? 'refused' : 'uncertain'
			}
			if (current === request) {
				current.status = status
				render()
			}
		},
	}
}
