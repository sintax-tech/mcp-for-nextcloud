/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const mcpTalkPreviewCap = 10
const mcpTalkDetailLimit = 10
const mcpTalkDefaultPage = 50
const mcpTalkMaxListPage = 50
const mcpTalkMaxMessagePage = 200
const mcpTalkLineLimit = 200
const mcpTalkMessageLimit = 1000
// Mark disallowed Cc (other than tab/LF) and non-preserved Cf (bidi, tags, ZWSP, non-initial BOM) with U+FFFD.
const mcpTalkUnsafeControls = /(?:(?![\t\n])\p{Cc}|(?![\u200C\u200D\u00AD])(?!(?:^\uFEFF))\p{Cf})+/gu
const mcpTalkUnsafeToken = /[\p{C}\p{Zl}\p{Zp}\uFFFD]/u
const mcpTalkAvatarPalette = ['#1b5db5', '#6236b8', '#1d6f35', '#9e4710', '#0e6b74', '#a32b52']

/** Return a non-empty cursor string or null. */
function mcpTalkNextToken(value) {
	return typeof value === 'string' && value !== '' ? value : null
}

/** Validate a page limit from tool input against the endpoint ceiling. */
function mcpTalkPageLimit(raw, max) {
	return Number.isInteger(raw) && raw >= 1 && raw <= max ? raw : mcpTalkDefaultPage
}

/** Validate the top-level structured payload for a Talk chat view. */
function mcpTalkValidData(data) {
	if (data.mode === 'unread' && Array.isArray(data.conversations)) return true
	return data.mode === 'messages' && typeof data.conversation?.token === 'string' && Array.isArray(data.messages)
}

/** Cap a string by Unicode code points, adding an ellipsis when truncated. */
function mcpTalkCap(text, maxLength) {
	const chars = Array.from(text)
	return chars.length > maxLength ? chars.slice(0, maxLength).join('') + '…' : text
}

/** Normalize line breaks and mark disallowed Cc and Cf runs with U+FFFD without dropping them. */
function mcpTalkMarkControls(value) {
	if (typeof value !== 'string') return ''
	return value
		.replace(/\r\n|[\r\p{Zl}\p{Zp}]/gu, '\n')
		.replace(mcpTalkUnsafeControls, '\uFFFD')
}

/** Neutralize a single-line Talk label, keeping joiners, soft hyphen and an initial BOM while marking unsafe controls. */
function mcpTalkLine(value, maxLength = mcpTalkLineLimit) {
	const text = mcpTalkMarkControls(value)
	const bom = text.startsWith('\uFEFF') ? '\uFEFF' : ''
	const rest = (bom ? text.slice(1) : text).replace(/[\t\n\p{Zs}]+/gu, ' ').replace(/^ +| +$/g, '')
	return mcpTalkCap(rest === '' ? '' : bom + rest, maxLength)
}

/** Neutralize a multi-line Talk message body, keeping tabs, LF, ZWNJ, ZWJ, soft hyphen and an initial BOM. */
function mcpTalkMessage(value, maxLength = mcpTalkMessageLimit) {
	return mcpTalkCap(mcpTalkMarkControls(value), maxLength)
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
	const cleaned = mcpTalkLine(name, 80).replace(/^\uFEFF/, '')
	const parts = cleaned.split(/ +/u).filter(Boolean)
	const letters = parts.slice(0, 2).map((part) => Array.from(part)[0] ?? '').join('')
	return (letters || 'T').toLocaleUpperCase(locale || 'en')
}

/** Format one Talk message's visible body with neutralization and safe fallbacks. */
function mcpTalkBodyText(message, translate, singleLine = false) {
	const raw = typeof message?.text === 'string' ? (singleLine ? mcpTalkLine(message.text, 140) : mcpTalkMessage(message.text)) : ''
	if (raw.replace(/^\uFEFF/, '').trim() !== '') return raw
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

/** Render the detail message list and busy state for the selected conversation. */
function mcpTalkRenderMessages(list, detailState, mode, messages, canRead, busy, locale, translate) {
	if (detailState === 'loading') {
		list.replaceChildren(mcpReadNode('li', translate('Loading…'), 'mcp-muted'))
	} else if (detailState === 'error') {
		list.replaceChildren(mcpReadNode('li', translate('Could not complete this action.'), 'mcp-muted'))
	} else if (detailState === 'cancelled') {
		list.replaceChildren(mcpReadNode('li', translate('Cancelled'), 'mcp-muted'))
	} else if (detailState === 'no-tools' || (mode === 'unread' && !canRead)) {
		list.replaceChildren(mcpReadNode('li', translate('Messages are unavailable without tool access. Check the response in the chat.'), 'mcp-muted'))
	} else if (messages.length > 0) {
		list.replaceChildren(...messages.map((item) => mcpTalkMessageItem(item, locale, translate)))
	} else {
		list.replaceChildren(mcpReadNode('li', translate('No messages to show.'), 'mcp-muted'))
	}
	list.setAttribute('aria-busy', String(detailState === 'loading' || busy))
}

/** Keep keyboard focus inside the visible card when a focused button disables. */
function mcpTalkRestoreFocus(focusId, feedbackNode, titleNode) {
	const target = focusId && document.getElementById(focusId)
	if (!target || target.closest('[hidden]')) return
	const nextFocus = target.disabled
		? (target.parentElement?.querySelector('button:not(:disabled)')
			?? (feedbackNode.textContent && !feedbackNode.closest('[hidden]') ? feedbackNode : titleNode))
		: target
	nextFocus?.focus({ preventScroll: true })
}
