/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: Pictogrammers
 * SPDX-License-Identifier: AGPL-3.0-or-later AND Apache-2.0
 */

const mcpMailIcons = {
	alert: 'M13 14H11V10H13M13 18H11V16H13M1 21H23L12 2Z',
	previous: 'M15.41 16.58L10.83 12 15.41 7.41 14 6 8 12 14 18Z',
	next: 'M8.59 16.58L13.17 12 8.59 7.41 10 6 16 12 10 18Z',
	attachment: 'M16.5 6V17.5A4 4 0 0 1 12.5 21.5A4 4 0 0 1 8.5 17.5V5A2.5 2.5 0 0 1 11 2.5A2.5 2.5 0 0 1 13.5 5V15.5A1 1 0 0 1 12.5 16.5A1 1 0 0 1 11.5 15.5V6H10V15.5A2.5 2.5 0 0 0 12.5 18A2.5 2.5 0 0 0 15 15.5V5A4 4 0 0 0 11 1A4 4 0 0 0 7 5V17.5A5.5 5.5 0 0 0 12.5 23A5.5 5.5 0 0 0 18 17.5V6Z',
	reply: 'M10 9V5L3 12L10 19V14.9C15 14.9 18.5 16.5 21 20C20 15 17 10 10 9Z',
}

/** @param {string} tag element name @param {string} classes CSS classes @param {string} text plain text @return {HTMLElement} */
function mcpMailNode(tag, classes = '', text = '') {
	const element = document.createElement(tag)
	element.className = classes
	element.textContent = text
	return element
}

/** @param {string} name MDI icon name @param {string} label accessible label for a standalone icon @return {SVGElement} */
function mcpMailIcon(name, label = '') {
	const namespace = 'http://www.w3.org/2000/svg'
	const icon = document.createElementNS(namespace, 'svg')
	const path = document.createElementNS(namespace, 'path')
	icon.setAttribute('class', 'mcp-icon')
	icon.setAttribute('viewBox', '0 0 24 24')
	if (label) {
		icon.setAttribute('role', 'img')
		icon.setAttribute('aria-label', label)
	} else {
		icon.setAttribute('aria-hidden', 'true')
	}
	path.setAttribute('d', mcpMailIcons[name])
	icon.append(path)
	return icon
}

/** @param {string} id DOM identifier @param {string} text translated label @param {Function} activate click callback
 * @param {string} classes button styling @param {string} icon optional MDI icon name @return {HTMLButtonElement} */
function mcpMailButton(id, text, activate, classes = '', icon = '') {
	const button = mcpMailNode('button', classes)
	button.type = 'button'
	button.id = id
	if (icon) button.append(mcpMailIcon(icon))
	button.append(mcpMailNode('span', '', text))
	if (activate) button.addEventListener('click', activate)
	return button
}

/** @param {string} iso Mail date with the account's offset @param {string} locale chat locale
 * @param {boolean} detail whether to include the year @return {string} localized date at the account's wall time */
function mcpMailDate(iso, locale, detail = false) {
	const local = typeof iso === 'string' ? new Date(iso.slice(0, 19) + 'Z') : null
	if (!local || !Number.isFinite(local.valueOf())) return ''
	return new Intl.DateTimeFormat(locale, { timeZone: 'UTC', month: 'short', day: 'numeric',
		hour: 'numeric', minute: 'numeric', ...(detail ? { year: 'numeric' } : {}) }).format(local)
}

/** @param {Array} addresses admitted display addresses @param {string} locale locale @param {boolean} full include address with name
 * @return {string} visible address list */
function mcpMailAddresses(addresses, locale, full = false) {
	return new Intl.ListFormat(locale).format((addresses ?? []).map(({ name, email }) =>
		name && email && full ? name + ' <' + email + '>' : name || email).filter(Boolean))
}

/** @param {object} data inbox or thread from the server @param {object} view translated labels and navigation callbacks
 * @return {HTMLElement} message summaries with read-only selection */
function mcpMailList(data, view) {
	const { t, locale, canRead, busy } = view
	const list = mcpMailNode('ul', 'mail-rows')
	for (const message of data.messages) {
		const item = mcpMailNode('li')
		const open = canRead && mcpMailId(message.id)
		const row = mcpMailNode(open ? 'button' : 'div', 'mail-row')
		row.id = 'mail-row-' + message.id
		row.dataset.unread = message.unread === true
		if (open) {
			row.type = 'button'
			row.disabled = busy
			row.addEventListener('click', (event) => view.open(event, message.id))
		}
		const from = mcpMailNode('bdi', 'mail-from', mcpMailAddresses(message.from, locale) || t('Unknown sender'))
		if (message.unread === true) from.append(mcpMailNode('span', 'mail-visually-hidden', ' ' + t('Unread')))
		const subject = mcpMailNode('span', 'mail-subject')
		subject.append(mcpMailNode('bdi', '', message.subject || t('No subject')))
		if (message.preview) subject.append(mcpMailNode('bdi', 'mcp-muted', ' · ' + message.preview))
		const when = mcpMailNode('span', 'mail-when mcp-muted')
		if (message.hasAttachments) when.append(mcpMailIcon('attachment', t('Attachments')))
		const time = mcpMailNode('time', '', mcpMailDate(message.date, locale))
		time.dateTime = message.date
		when.append(time)
		row.append(from, subject, when)
		item.append(row)
		list.append(item)
	}
	return data.messages.length ? list : mcpMailNode('p', 'mcp-muted', t('No messages'))
}

/** @param {object} data mail inbox projection @param {object} view translated labels, state and callbacks
 * @return {HTMLElement} folder picker, native filter buttons and subject search */
function mcpMailToolbar(data, view) {
	const { t } = view
	const toolbar = mcpMailNode('div', 'mail-toolbar')
	const folders = data.folders
	const current = folders.find(({ mailboxId }) => mailboxId === view.folder)
	if (folders.length > 1 && view.canRead) {
		const picker = mcpMailNode('select')
		picker.id = 'mail-folder'
		picker.setAttribute('aria-label', t('Folder'))
		const prompt = mcpMailNode('option', '', t('Choose a folder'))
		prompt.value = ''
		prompt.disabled = true
		picker.append(prompt)
		for (const folder of folders) {
			const option = mcpMailNode('option', '', folder.path)
			option.value = String(folder.mailboxId)
			picker.append(option)
		}
		picker.value = current ? String(current.mailboxId) : ''
		picker.disabled = view.busy
		picker.addEventListener('change', (event) => view.filter(event, Number(picker.value), 'all', ''))
		toolbar.append(picker)
	} else {
		const title = mcpMailNode('h2', '', current?.path || t('Messages'))
		title.id = 'mail-heading'
		title.tabIndex = -1
		toolbar.append(title)
	}
	if (!current || !view.canRead) return toolbar
	const filters = mcpMailNode('div', 'mail-controls')
	filters.setAttribute('role', 'group')
	filters.setAttribute('aria-label', t('Message filter'))
	const form = mcpMailNode('form', 'mail-search')
	const input = mcpMailNode('input')
	input.id = 'mail-search'
	input.type = 'search'
	input.maxLength = 256
	input.placeholder = t('Search by subject')
	input.setAttribute('aria-label', t('Search by subject'))
	input.value = view.subject
	input.disabled = view.busy
	input.addEventListener('input', () => view.draft(input.value))
	for (const [filter, label] of [['unread', 'Unread'], ['all', 'All'], ['attachments', 'With attachments']]) {
		const button = mcpMailButton('mail-filter-' + filter, t(label), (event) => view.filter(event, current.mailboxId, filter, input.value))
		button.disabled = view.busy
		button.setAttribute('aria-pressed', String(view.filterName === filter))
		filters.append(button)
	}
	const search = mcpMailButton('mail-search-submit', t('Search'))
	search.type = 'submit'
	search.disabled = view.busy
	form.addEventListener('submit', (event) => {
		event.preventDefault()
		view.filter(event, current.mailboxId, view.filterName ?? 'all', input.value)
	})
	form.append(input, search)
	toolbar.append(filters, form)
	return toolbar
}

/** @param {object} data mail inbox projection @param {object} view labels and page actions @return {HTMLElement} inbox page controls */
function mcpMailPager(data, view) {
	const pager = mcpMailNode('div', 'mail-pager')
	pager.append(mcpMailNode('span', 'mcp-muted', view.t('Messages on this page: %s').replace('%s', String(data.count))))
	if (view.canRead) {
		const nav = mcpMailNode('nav', 'mcp-actions')
		for (const [direction, label, enabled] of [['previous', 'Previous page', view.hasPrevious], ['next', 'Next page', Boolean(data.nextCursor)]]) {
			const text = view.t(label)
			const button = mcpMailButton('mail-' + direction, '', (event) => view.page(event, direction), 'mcp-icon-button', direction)
			button.setAttribute('aria-label', text)
			button.title = text
			button.disabled = view.busy || !enabled
			nav.append(button)
		}
		pager.append(nav)
	}
	return pager
}

/** @param {object} message admitted message @param {object} view translated labels and action callbacks
 * @return {HTMLElement} message reader with inert body and attachment metadata */
function mcpMailDetail(message, view) {
	const { t, locale } = view
	const section = mcpMailNode('section')
	const heading = mcpMailNode('div', 'mail-heading')
	const title = mcpMailNode('h2', '', message.subject || t('No subject'))
	title.id = 'mail-heading'
	title.dir = 'auto'
	title.tabIndex = -1
	if (view.canBack) heading.append(mcpMailButton('mail-back', t('Back to messages'), view.back, '', 'previous'))
	heading.append(title)
	const meta = mcpMailNode('dl', 'mail-meta')
	for (const [key, value] of [
		['From', mcpMailAddresses(message.from, locale, true)],
		['Recipients', mcpMailAddresses(message.to, locale, true)],
		['Date', mcpMailDate(message.date, locale, true)],
	]) {
		const detail = mcpMailNode('dd')
		detail.append(mcpMailNode('bdi', '', value || '—'))
		meta.append(mcpMailNode('dt', '', t(key)), detail)
	}
	const body = mcpMailNode('div', 'mail-body', message.body.text)
	body.id = 'mail-body'
	body.tabIndex = 0
	body.setAttribute('role', 'region')
	body.setAttribute('aria-label', t('Message body'))
	if (Array.isArray(message.body.links) && message.body.links.length) {
		const destinations = message.body.links.map(({ number, url }) => '[' + number + '] ' + url).join('\n')
		body.append(mcpMailNode('div', 'mail-link-destinations', destinations))
	}
	section.append(heading, mcpMailNode('p', 'mcp-muted', t('Message #%s').replace('%s', String(message.id))), meta, body)
	if (message.body.truncated) section.append(mcpMailNode('p', 'mcp-muted', t('The message body was shortened.')))
	const notice = mcpMailNode('p', 'mail-notice')
	notice.append(mcpMailIcon('alert'), mcpMailNode('span', '', t('The content comes from the sender. Remote images are blocked.')))
	section.append(notice)
	if (message.attachments.length) section.append(mcpMailAttachments(message, view))
	const actions = mcpMailNode('div', 'mail-actions')
	if (view.canRequest) {
		const reply = mcpMailButton('mail-reply', t('Reply'), (event) => view.send(event, 'reply'), 'mcp-primary', 'reply')
		const forward = mcpMailButton('mail-forward', t('Forward'), (event) => view.send(event, 'forward'))
		reply.disabled = forward.disabled = view.locked
		actions.append(reply, forward)
	}
	section.append(actions, mcpMailNode('p', 'mcp-muted', t(view.canRequest
		? 'These buttons ask the chat to prepare a plan for your review.' : 'Ask in chat to act on this message.')))
	return section
}

/** @param {object} message admitted attachment metadata @param {object} view translated labels and actions
 * @return {HTMLElement} attachments and a save request per eligible part */
function mcpMailAttachments(message, view) {
	const { t, locale } = view
	const section = mcpMailNode('section')
	const list = mcpMailNode('ul', 'mail-attachments')
	for (const [index, part] of message.attachments.entries()) {
		const item = mcpMailNode('li', 'mail-attachment')
		const name = part.name || t('Attachment %s').replace('%s', () => part.id)
		const label = mcpMailNode('span', 'mail-attachment-name')
		label.append(mcpMailIcon('attachment'), mcpMailNode('bdi', '', name))
		if (Number.isFinite(part.size)) {
			const unit = part.size >= 1000 ? 'kilobyte' : 'byte'
			const size = new Intl.NumberFormat(locale, { style: 'unit', unit, maximumFractionDigits: 1 })
			label.append(mcpMailNode('span', 'mcp-muted', size.format(unit === 'byte' ? part.size : part.size / 1000)))
		}
		item.append(label)
		if (view.canRequest && part.canRequest && mcpMailPartId(part.id)) {
			const save = mcpMailButton('mail-save-' + index, t('Save attachment to Files'), (event) => view.send(event, 'save', part))
			save.setAttribute('aria-label', t('Save attachment to Files: %s').replace('%s', () => name))
			save.disabled = view.locked
			item.append(save)
		}
		list.append(item)
	}
	section.append(mcpMailNode('h3', '', t('Attachments')), list)
	if (message.attachmentCount > message.attachments.length) section.append(mcpMailNode('p', 'mcp-muted', t('Only some attachments are shown.')))
	return section
}
