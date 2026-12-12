/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const mcpTalkPreviewCap = 10
const mcpTalkDetailLimit = 10
const mcpTalkLineLimit = 200
const mcpTalkMessageLimit = 1000
// Mark bidi, tags, zero-width spaces and non-initial BOM with U+FFFD; preserve ZWNJ, ZWJ, soft hyphen and an initial BOM.
const mcpTalkNonPreservedFormat = /(?:(?![\u200C\u200D\u00AD])(?!(?:^\uFEFF))\p{Cf})+/gu
const mcpTalkUnsafeToken = /[\p{C}\p{Zl}\p{Zp}\uFFFD]/u
const mcpTalkAvatarPalette = ['#1b5db5', '#6236b8', '#1d6f35', '#9e4710', '#0e6b74', '#a32b52']
const mcpTalkFeedback = {
	sending: 'Sending…',
	reply: 'Reply request sent to the chat.',
	summarize: 'Summary request sent to the chat.',
	refused: 'The host refused the message. Try again or reply in the chat.',
	uncertain: 'Delivery could not be verified. Check the chat before trying again.',
	expired: 'This view is no longer active. Check the chat.',
}

/** Cap a string by Unicode code points, adding an ellipsis when truncated. */
function mcpTalkCap(text, maxLength) {
	const chars = Array.from(text)
	return chars.length > maxLength ? chars.slice(0, maxLength).join('') + '…' : text
}

/** Neutralize a single-line Talk label, keeping natural shaping characters and marking other format controls with U+FFFD. */
function mcpTalkLine(value, maxLength = mcpTalkLineLimit) {
	if (typeof value !== 'string') return ''
	const cleaned = value
		.replace(mcpTalkNonPreservedFormat, '\uFFFD')
		.replace(/[\p{Cc}\p{Zl}\p{Zp}\s]+/gu, ' ')
		.trim()
	return mcpTalkCap(cleaned, maxLength)
}

/** Neutralize a multi-line Talk message body, keeping tabs, line feeds, ZWNJ, ZWJ, soft hyphen and initial BOM. */
function mcpTalkMessage(value, maxLength = mcpTalkMessageLimit) {
	if (typeof value !== 'string') return ''
	const cleaned = value
		.replace(mcpTalkNonPreservedFormat, '\uFFFD')
		.replace(/\r\n|[\r\p{Zl}\p{Zp}]/gu, '\n')
		.replace(/(?:(?![\t\n])\p{Cc})+/gu, '')
	return mcpTalkCap(cleaned, maxLength)
}

/** Format one localized template with named placeholders in a single pass. */
function mcpTalkText(translate, key, values) {
	return translate(key).replace(/\{(\w+)\}/g, (match, name) => values[name] ?? match)
}

/** Check whether a conversation token is an opaque, clean identifier safe to quote in a chat request. */
function mcpTalkSafeToken(token, translate) {
	if (typeof token !== 'string' || mcpTalkUnsafeToken.test(token) || !/^[a-z0-9]{4,30}$/.test(token)) return false
	return translate('“%s”').split('%s').every((quote) => !quote || !token.includes(quote))
}

/** Deterministic high-contrast avatar background color for one conversation. */
function mcpTalkAvatarColor(seed) {
	let hash = 0
	for (const char of Array.from(String(seed || ''))) {
		hash = ((hash * 31) + char.codePointAt(0)) >>> 0
	}
	return mcpTalkAvatarPalette[hash % mcpTalkAvatarPalette.length]
}

/** Up to two initials derived from the neutralized conversation display name. */
function mcpTalkInitials(name, locale) {
	const parts = mcpTalkLine(name, 80).split(/\s+/u).filter(Boolean)
	const letters = parts.slice(0, 2).map((part) => Array.from(part)[0] ?? '').join('')
	return (letters || 'T').toLocaleUpperCase(locale || 'en')
}

/** Format one Talk message's visible body with neutralization and safe fallbacks. */
function mcpTalkBodyText(message, translate, singleLine = false) {
	const raw = typeof message?.text === 'string' ? (singleLine ? mcpTalkLine(message.text, 140) : mcpTalkMessage(message.text)) : ''
	if (raw.trim() !== '') return raw
	if (message?.hasAttachment === true || message?.attachmentId != null) return translate('Attachment')
	const type = mcpTalkLine(message?.type, 80)
	return type && type !== 'comment' ? type : translate('No message text')
}

/** Build a single-line preview string for one conversation row from its latest message. */
function mcpTalkPreviewLine(message, translate) {
	if (!message) return ''
	const author = mcpTalkLine(message.actorDisplayName, 60)
	const body = mcpTalkBodyText(message, translate, true)
	return author ? author + ': ' + body : body
}

/** Format a Unix timestamp in seconds using the active locale. */
function mcpTalkTimestamp(timestamp, locale) {
	if (!Number.isFinite(timestamp) || timestamp <= 0) return ''
	const date = new Date(timestamp * 1000)
	if (!Number.isFinite(date.getTime())) return ''
	return new Intl.DateTimeFormat(locale || 'en', {
		month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit',
	}).format(date)
}

/** Build one keyboard-accessible unread conversation row using textContent only. */
function mcpTalkConversationRow(conversation, preview, selectedToken, locale, translate, choose) {
	const name = mcpTalkLine(conversation.displayName) || translate('Conversation')
	const button = mcpReadNode('button', '', 'talk-row')
	button.type = 'button'
	button.id = 'talk-conv-' + String(conversation.token ?? '')
	button.setAttribute('aria-current', conversation.token === selectedToken ? 'true' : 'false')
	button.addEventListener('click', () => choose(conversation))

	const avatar = mcpReadNode('span', mcpTalkInitials(name, locale), 'talk-avatar')
	avatar.setAttribute('aria-hidden', 'true')
	avatar.style.backgroundColor = mcpTalkAvatarColor(conversation.token || name)

	const body = mcpReadNode('span', '', 'talk-row-body')
	body.append(mcpReadNode('strong', name, 'talk-row-name'))
	body.append(mcpReadNode('span', mcpTalkPreviewLine(preview, translate), 'talk-row-preview'))

	const unread = Number.isSafeInteger(conversation.unreadMessages) ? conversation.unreadMessages : 0
	const countText = unread.toLocaleString(locale || 'en')
	const badge = mcpReadNode('span', countText, 'talk-count')
	badge.setAttribute('aria-label', mcpTalkText(translate, 'Unread messages: {count}', { count: countText }))

	button.append(avatar, body, badge)
	const item = document.createElement('li')
	item.append(button)
	return item
}

/** Build one neutralized message item using textContent only. */
function mcpTalkMessageItem(message, locale, translate) {
	const item = mcpReadNode('li', '', 'talk-message')
	const head = mcpReadNode('div', '', 'talk-msg-head')
	const author = mcpTalkLine(message?.actorDisplayName) || translate('Participant')
	head.append(mcpReadNode('strong', author))
	const formattedTime = mcpTalkTimestamp(message?.timestamp, locale)
	if (formattedTime) {
		const time = mcpReadNode('time', formattedTime, 'talk-msg-time')
		time.setAttribute('datetime', new Date(message.timestamp * 1000).toISOString())
		head.append(time)
	}
	const body = mcpReadNode('p', mcpTalkBodyText(message, translate, false), 'talk-msg-body')
	item.append(head, body)
	return item
}

/** Keep trusted-click chat requests bound to the currently selected Talk conversation. */
function createMcpTalkActions() {
	let current = null
	let toolInfo

	function invalidate() {
		if (current) current = { ...current, status: 'expired' }
	}

	return {
		bind(token) {
			current = typeof token === 'string' ? { token, status: 'ready' } : null
		},
		clear() {
			current = null
		},
		invalidate,
		context(info) {
			if (info?.id !== toolInfo?.id || info?.tool?.name !== toolInfo?.tool?.name) invalidate()
			toolInfo = info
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
			if (current === request) {
				current.status = status
				render()
			}
		},
	}
}
