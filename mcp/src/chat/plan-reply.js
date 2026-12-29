/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const mcpPlanInlineMarkup = /\\[\s\S]|`([^`]+)`|\*\*((?:\\[\s\S]|[^*\\])+?)\*\*|\*((?:\\[\s\S]|[^*\\])+?)\*/gu
// The server uses U+FFFD to show where it replaced format characters in the card projection.
const mcpPlanUnsafeReplyText = /[\p{C}\p{Zl}\p{Zp}\uFFFD]/u
const mcpPlanReplyFeedback = {
	sending: 'Sending…',
	confirmed: 'Confirmation sent to the chat.',
	cancelled: 'Cancellation sent to the chat.',
	refused: 'The host refused the message. Try again or reply in the chat.',
	uncertain: 'Delivery could not be verified. Check the chat before trying again.',
	expired: 'This plan is no longer active in this card. Check the chat.',
}

/** Return the action and targets already identifiable in the rendered plan. */
function mcpPlanReplyFields(card, readable) {
	const action = readable(card.title).trim()
	if (!action || mcpPlanUnsafeReplyText.test(card.title) || card.omittedRows > 0) return null
	// A shortened target or list item cannot be approved from here: the complete one is in the chat.
	if (card.replyInChat === true) return null
	const targets = []
	for (const row of card.rows) {
		if (row.kind !== 'target') continue
		const line = typeof row.text === 'string' ? row.text : ''
		if (!line || line.includes('…') || mcpPlanUnsafeReplyText.test(line)) return null
		const values = Array.from(line.matchAll(mcpPlanInlineMarkup), (match) => {
			const value = match[1] ?? match[2] ?? match[3]
			return value === undefined ? '' : readable(match[0]).trim()
		}).filter(Boolean)
		if (values.length === 0) return null
		targets.push(...values)
	}
	const values = [action, ...targets]
	if (targets.length === 0 || values.join(' ').length > 500) return null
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
		/**
		 * Check the displayed targets against the delimiters for the current chat locale.
		 * @param {Function} translate translates the quote pattern
		 * @return {boolean} whether all targets can be quoted unambiguously
		 */
		available(translate) {
			const quotes = translate('“%s”').split('%s')
			return current?.fields != null && current.fields.targets.every((target) =>
				quotes.every((quote) => !target.includes(quote)))
		},
		get enabled() { return current?.status === 'ready' || current?.status === 'refused' },
		get feedback() { return mcpPlanReplyFeedback[current?.status] ?? '' },
		get heading() {
			if (current?.status === 'confirmed') return 'Plan · confirmation sent'
			if (current?.status === 'cancelled') return 'Plan · cancellation sent'
			return 'Plan · nothing saved yet'
		},
		invalidate,
		/**
		 * Invalidate the previous reply when the host changes the active tool call.
		 * @param {{id?: number|string, tool?: {name?: string}}|undefined} info tool information from the host
		 * @return {void}
		 */
		context(info) {
			if (info?.id !== toolInfo?.id || info?.tool?.name !== toolInfo?.tool?.name) invalidate()
			toolInfo = info
		},
		/**
		 * Record a result and determine whether the view should render it.
		 * @param {object} result structured content containing the original tool and plan state
		 * @param {object} card card projection with display rows
		 * @param {Function} readable converts inline markup to the displayed text
		 * @param {boolean} hasCard whether a card is already displayed
		 * @return {boolean} true to draw the result, including an expired copy in an empty view, false to keep the current card
		 */
		result(result, card, readable, hasCard) {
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
			const replayed = seen.has(key)
			if (replayed && hasCard) return false
			current = { fields, status: replayed ? 'expired' : 'ready' }
			seen.add(key)
			return true
		},
		/**
		 * Send one visible reply and apply the delivery status only to its source plan.
		 * @param {MouseEvent} event trusted button activation, including keyboard activation
		 * @param {'confirmed'|'cancelled'} choice user's response to the plan
		 * @param {object} bridge connected MCP Apps bridge
		 * @param {Function} translate translates labels and the target delimiters
		 * @param {string} locale language of the card
		 * @param {Function} render redraws the card after a delivery status change
		 * @return {Promise<void>}
		 */
		async send(event, choice, bridge, translate, locale, render) {
			if (event?.isTrusted !== true || !this.enabled || !this.available(translate)) return
			const request = current
			const { action, targets } = request.fields
			const quotes = translate('“%s”')
			const target = new Intl.ListFormat(locale).format(targets.map((value) => quotes.replace('%s', () => value)))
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
