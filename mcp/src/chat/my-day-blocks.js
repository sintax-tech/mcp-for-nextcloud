/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Create a plain-text DOM element with optional class name. */
function mcpMyDayEl(tag, text = '', className = '') {
	const element = document.createElement(tag)
	if (text) element.textContent = text
	if (className) element.className = className
	return element
}

/** Replace the `{count}` placeholder in a localized label. */
function mcpMyDayCount(pattern, count) {
	return pattern.replace('{count}', String(count))
}

/** Build locale- and timezone-aware date/time formatters with UTC fallback. */
function mcpMyDayFormatters(locale, rawZone) {
	let zone = typeof rawZone === 'string' && rawZone ? rawZone : 'UTC'
	try { new Intl.DateTimeFormat(locale, { timeZone: zone }) } catch { zone = 'UTC' }
	const dayKey = new Intl.DateTimeFormat('en', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' })
	const timeFmt = new Intl.DateTimeFormat(locale, { timeZone: zone, hour: '2-digit', minute: '2-digit' })
	const headingFmt = new Intl.DateTimeFormat(locale, { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' })
	const shortFmt = new Intl.DateTimeFormat(locale, { timeZone: zone, day: 'numeric', month: 'short' })

	function localDay(date) {
		const parts = Object.fromEntries(dayKey.formatToParts(date).map(({ type, value }) => [type, value]))
		return [parts.year.padStart(4, '0'), parts.month, parts.day].join('-')
	}

	function parse(iso) {
		if (typeof iso !== 'string' || !iso) return null
		const ms = Date.parse(iso)
		return Number.isFinite(ms) ? new Date(ms) : null
	}

	function shiftDay(dateStr, deltaDays) {
		const ms = Date.parse(dateStr + 'T00:00:00Z')
		if (!Number.isFinite(ms)) return ''
		return new Date(ms + deltaDays * 86_400_000).toISOString().slice(0, 10)
	}

	return {
		zone,
		dayHeading(dateStr) {
			const date = parse(dateStr + 'T00:00:00Z')
			if (!date) return dateStr || ''
			const text = headingFmt.format(date)
			return text ? text.charAt(0).toUpperCase() + text.slice(1) : ''
		},
		clock(iso) {
			const date = parse(iso)
			return date ? timeFmt.format(date) : ''
		},
		mailStamp(iso, todayStr, translate) {
			const date = parse(iso)
			if (!date) return ''
			const day = localDay(date)
			if (day === todayStr) return timeFmt.format(date)
			if (day === shiftDay(todayStr, -1)) return translate('yesterday')
			return shortFmt.format(date)
		},
	}
}

/** Build one two-column row inside a tile list. */
function mcpMyDayRow(metaText, mainNodes, options = {}) {
	const item = mcpMyDayEl('li', '', 'myday-row')
	if (options.muted) item.dataset.muted = 'true'
	const meta = mcpMyDayEl('span', metaText, 'myday-meta')
	if (options.warn) meta.dataset.warn = 'true'
	const content = mcpMyDayEl('span', '', 'myday-text')
	for (const child of mainNodes) content.append(child)
	item.append(meta, content)
	return item
}

/** Render the Calendar block into its body and badge elements. */
function mcpMyDayRenderCalendar(block, countEl, bodyEl, fmt, translate) {
	if (!block?.available) {
		countEl.hidden = true
		bodyEl.replaceChildren(mcpMyDayEl('p', translate('Not available'), 'mcp-muted'))
		return false
	}
	const events = Array.isArray(block.events) ? block.events : []
	const count = Number.isInteger(block.count) ? block.count : events.length
	countEl.textContent = block.scanLimited ? count + '+' : String(count)
	countEl.hidden = block.truncated && count === 0
	if (events.length === 0) {
		bodyEl.replaceChildren(mcpMyDayEl('p', translate(block.truncated ? 'Calendar results are incomplete.' : 'No events today'), 'mcp-muted'))
		return true
	}
	const list = mcpMyDayEl('ul', '', 'myday-list')
	for (const event of events) {
		const time = event.allDay ? translate('All day') : fmt.clock(event.start)
		const redacted = event.redacted === true
		const free = event.availability === 'free' && !redacted
		const nodes = [mcpMyDayEl('span', redacted ? translate('Event without details') : String(event.summary ?? ''))]
		if (!redacted && event.participates === true) {
			nodes.push(mcpMyDayEl('span', translate('You participate'), 'myday-chip'))
		}
		if (free) {
			nodes.push(mcpMyDayEl('span', translate('Free'), 'myday-chip'))
		} else if (!redacted && event.informative === true) {
			nodes.push(mcpMyDayEl('span', translate('Informational'), 'myday-chip'))
		}
		list.append(mcpMyDayRow(time, nodes, { muted: redacted || free || event.informative === true }))
	}
	bodyEl.replaceChildren(list)
	if (block.scanLimited) bodyEl.append(mcpMyDayEl('p', translate('Calendar results are incomplete.'), 'myday-note'))
	return true
}

/** Render the Tasks block into its body and badge elements. */
function mcpMyDayRenderTasks(block, countEl, bodyEl, fmt, translate) {
	if (!block?.available) {
		countEl.hidden = true
		bodyEl.replaceChildren(mcpMyDayEl('p', translate('Not available'), 'mcp-muted'))
		return false
	}
	const tasks = Array.isArray(block.tasks) ? block.tasks : []
	const total = (Number.isInteger(block.overdueCount) ? block.overdueCount : 0)
		+ (Number.isInteger(block.todayCount) ? block.todayCount : 0)
	countEl.textContent = block.scanLimited ? total + '+' : String(total)
	countEl.hidden = block.truncated && total === 0
	if (tasks.length === 0) {
		bodyEl.replaceChildren(mcpMyDayEl('p', translate(block.truncated ? 'Task results are incomplete.' : 'No tasks due'), 'mcp-muted'))
		return true
	}
	const list = mcpMyDayEl('ul', '', 'myday-list')
	for (const task of tasks) {
		const overdue = task.overdue === true
		const meta = overdue ? translate('overdue')
			: task.allDay ? translate('today') : (fmt.clock(task.due) || translate('today'))
		list.append(mcpMyDayRow(meta, [mcpMyDayEl('span', String(task.summary ?? ''))], { warn: overdue }))
	}
	bodyEl.replaceChildren(list)
	if (block.scanLimited) bodyEl.append(mcpMyDayEl('p', translate('Task results are incomplete.'), 'myday-note'))
	return true
}

/** Render the Unread Mail block into its body and badge elements. */
function mcpMyDayRenderMail(block, countEl, bodyEl, fmt, todayStr, translate) {
	if (!block?.available) {
		countEl.hidden = true
		bodyEl.replaceChildren(mcpMyDayEl('p', translate('Not available'), 'mcp-muted'))
		return false
	}
	const messages = Array.isArray(block.messages) ? block.messages : []
	const known = Number.isInteger(block.unreadCount)
	const count = known ? block.unreadCount : messages.length
	const exact = known && block.countExact === true
	countEl.textContent = exact ? String(count) : count + '+'
	countEl.hidden = !exact && count === 0
	if (messages.length === 0) {
		const empty = exact && count === 0 && !block.truncated && !block.messagesPartial
		bodyEl.replaceChildren(mcpMyDayEl('p', translate(empty ? 'No unread mail' : 'Unread mail previews are unavailable.'), 'mcp-muted'))
		return true
	}
	const list = mcpMyDayEl('ul', '', 'myday-list')
	for (const msg of messages) {
		const sender = String(msg.sender ?? '')
		const subject = String(msg.subject ?? '')
		const text = sender && subject ? sender + ' — ' + subject : (subject || sender || translate('(no subject)'))
		list.append(mcpMyDayRow(fmt.mailStamp(msg.date, todayStr, translate), [mcpMyDayEl('span', text)]))
	}
	bodyEl.replaceChildren(list)
	if (block.messagesPartial) bodyEl.append(mcpMyDayEl('p', translate('Some unread mail previews are unavailable.'), 'myday-note'))
	return true
}

/** Render the Talk block, keeping mention wording truthful when inspection was bounded. */
function mcpMyDayRenderTalk(block, countEl, bodyEl, translate) {
	if (!block?.available) {
		countEl.hidden = true
		bodyEl.replaceChildren(mcpMyDayEl('p', translate('Not available'), 'mcp-muted'))
		return false
	}
	const conversations = Array.isArray(block.conversations) ? block.conversations : []
	const mentions = Number.isInteger(block.mentionCount) ? block.mentionCount : 0
	const unread = Number.isInteger(block.unreadConversations) ? block.unreadConversations : conversations.length
	const limited = block.mentionScanLimited === true
	const incomplete = block.truncated || limited || block.conversationsExact !== true
	if (mentions > 0) {
		const pattern = limited ? '{count}+ mentions' : (mentions === 1 ? '{count} mention' : '{count} mentions')
		countEl.textContent = mcpMyDayCount(translate(pattern), mentions)
	} else if (unread > 0) {
		const pattern = block.conversationsExact === true ? '{count} unread' : '{count}+ unread'
		countEl.textContent = mcpMyDayCount(translate(pattern), unread)
	} else {
		countEl.textContent = '0'
	}
	countEl.hidden = incomplete && unread === 0 && mentions === 0

	const children = []
	if (conversations.length === 0) {
		children.push(mcpMyDayEl('p', translate(incomplete ? 'Talk results are incomplete.' : 'No unread conversations'), 'mcp-muted'))
	} else {
		const list = mcpMyDayEl('ul', '', 'myday-list')
		for (const conv of conversations) {
			const author = typeof conv.author === 'string' ? conv.author : ''
			const preview = typeof conv.preview === 'string' ? conv.preview : ''
			let text
			if (author && preview) {
				text = author + ': ' + preview
			} else if (preview) {
				text = preview
			} else if (Number.isInteger(conv.unreadCount) && conv.unreadCount > 0) {
				const unit = conv.unreadCount === 1 ? '{count} unread message' : '{count} unread messages'
				text = mcpMyDayCount(translate(unit), conv.unreadCount)
			} else {
				text = translate('Unread conversation')
			}
			list.append(mcpMyDayRow(String(conv.roomName ?? ''), [mcpMyDayEl('span', text)]))
		}
		children.push(list)
	}
	if (limited) {
		children.push(mcpMyDayEl('p', translate('Mentions checked only in recent unread messages.'), 'myday-note'))
	}
	bodyEl.replaceChildren(...children)
	return true
}
