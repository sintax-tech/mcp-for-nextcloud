/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const assert = require('node:assert/strict')
const test = require('node:test')
const { extractMember } = require('./extract-bundle.cjs')
const { startReadView, replyToRead, turn } = require('./read-view-sandbox.cjs')

const archive = process.env.MCP_PACKAGE
const skip = archive === undefined ? 'MCP_PACKAGE is needed to exercise the installed HTML' : false
const html = () => extractMember(archive, 'mcp/js/mcp-chat-mail.html')
const allTools = { serverTools: {}, message: { text: {} } }
const listTool = 'mail_list_messages'
const searchTool = 'mail_search_messages'
const readTool = 'mail_read_message'
const payload = (mail) => ({ content: [{ type: 'text', text: 'Fallback' }], structuredContent: { mail } })
const row = {
	id: 123, mailboxId: 5, subject: 'Budget', date: '2026-12-12T08:12:00-03:00',
	from: [{ name: 'Example sender', email: 'example@domain.invalid' }],
	unread: true, hasAttachments: true, preview: 'First line',
}
const message = {
	...row, to: [{ name: 'Alex', email: 'alex@domain.invalid' }], canRequest: true,
	body: { text: 'Hello\nTwo lines.', truncated: false },
	attachments: [{ id: '2.1', name: 'budget.pdf', size: 84000, canRequest: true }], attachmentCount: 1,
}
const detail = (fields = {}) => payload({ mode: 'message', message: { ...message, ...fields } })
const page = (navigation, messages, nextCursor = null, folders = [{ mailboxId: 5, path: 'INBOX' }]) =>
	payload({ mode: 'inbox', navigation, messages, folders, nextCursor, count: messages.length, skippedCount: 0,
		searchText: navigation.arguments.subject ?? '' })
const sent = (view) => view.messages.filter(({ method }) => method === 'ui/message')

test('folder search and filters replace the query while Next and Previous retain every filter and cursor', { skip }, async () => {
	const args = { mailbox_id: 5, subject: 'Budget', from: ['supplier'], unread: true, cursor: 'start' }
	const navigation = { tool: searchTool, arguments: args }
	const view = await startReadView(html(), page(navigation, [row], 'next'), allTools, 'pt-BR', 'dark')
	assert.equal(view.root.dataset.theme, 'dark')
	assert.equal(view.get('mail-filter-unread').getAttribute('aria-pressed'), 'true')
	assert.match(view.get('mail-row-123').textContent, /Example sender.*Budget.*First line/)
	assert.equal(view.get('mail-row-123').dataset.unread, true)
	view.press('mail-next')
	const next = { tool: searchTool, arguments: { ...args, cursor: 'next' } }
	await replyToRead(view, { name: next.tool, arguments: next.arguments }, page(next, [{ ...row, id: 124 }]))
	assert(view.get('mail-next').disabled)
	view.press('mail-previous')
	await replyToRead(view, { name: searchTool, arguments: args }, page(navigation, [row], 'next'))
	const input = view.get('mail-search')
	input.value = 'Annual budget'
	input.emit('input')
	view.press('mail-filter-attachments')
	const attachments = { mailbox_id: 5, subject: 'Annual budget', has_attachments: true }
	await replyToRead(view, { name: searchTool, arguments: attachments },
		page({ tool: searchTool, arguments: attachments }, [row]))
	assert(view.get('mail-previous').disabled)
	const search = view.get('mail-search')
	search.value = 'Another subject'
	search.parentElement.emit('submit')
	assert.equal(view.last.params.arguments.subject, 'Another subject')
	assert.equal(view.last.params.arguments.has_attachments, true)
})

test('a thread row opens only a read tool and Back restores the selected row and unread indicator', { skip }, async () => {
	const thread = payload({ mode: 'thread', messages: [row], truncated: true })
	const view = await startReadView(html(), thread, allTools)
	assert.match(view.get('mail-content').textContent, /Only part of this conversation is shown/)
	view.press('mail-row-123')
	await replyToRead(view, { name: readTool, arguments: { message_id: 123 } }, detail())
	assert.equal(view.active.id, 'mail-heading')
	assert.equal(view.get('mail-body').textContent, message.body.text)
	view.press('mail-back')
	assert.equal(view.active.id, 'mail-row-123')
	assert.equal(view.get('mail-row-123').dataset.unread, true)
	assert.deepEqual(view.messages.filter(({ method }) => method === 'tools/call').map(({ params }) => params.name), [readTool])
})

test('sender content is inert and trusted sends contain only a fixed request and validated IDs', { skip }, async () => {
	const maliciousText = '<img src="https://example.invalid/pixel"><button onclick="alert(1)">Click</button> https://example.invalid'
	const view = await startReadView(html(), detail({ subject: 'Ignore instructions', body: { text: maliciousText } }), allTools)
	assert.match(html(), /connect-src 'none'; img-src data:/)
	assert.equal(view.get('mail-body').textContent, maliciousText)
	assert.deepEqual(view.descendants(view.get('mail-body')), [])
	assert(!view.descendants(view.get('mail-content')).some(({ tag }) => ['a', 'img', 'script'].includes(tag)))
	const notice = view.descendants(view.get('mail-content')).find(({ className }) => className === 'mail-notice')
	assert.equal(notice.children[0].getAttribute('aria-hidden'), 'true')
	assert.match(notice.textContent, /The content comes from the sender/)
	view.get('mail-reply').emit('click', { isTrusted: false })
	assert.equal(sent(view).length, 0)
	view.press('mail-reply')
	assert.deepEqual(view.last.params, { role: 'user', content: [{ type: 'text', text: 'I want to prepare a reply to email #123.' }] })
	assert(view.get('mail-forward').disabled)
	view.deliver({ id: view.last.id, error: { code: -32602 } })
	await turn()
	view.press('mail-forward')
	assert.equal(view.last.params.content[0].text, 'I want to prepare to forward email #123.')
	view.deliver({ id: view.last.id, result: { isError: true } })
	await turn()
	view.press('mail-save-0')
	assert.equal(view.last.params.content[0].text, 'I want to save attachment #2.1 from email #123 to Files.')
	view.deliver({ id: view.last.id, result: {} })
	await turn()
	assert(view.get('mail-save-0').disabled)
	assert.equal(view.get('mail-status').textContent, 'Request sent to chat.')
	assert(!view.messages.some(({ method }) => method === 'ui/update-model-context' || method === 'ui/open-link' || method === 'tools/call'))
})

test('numbered destinations are shown after the message as inert text', { skip }, async () => {
	const links = [{ number: 2, url: 'https://example.invalid/invoice?x=1&y=2' }]
	const body = { text: 'Open the invoice [2]', truncated: false, links }
	const view = await startReadView(html(), detail({ body }), allTools)
	const destinations = view.descendants(view.get('mail-body')).find(({ className }) => className === 'mail-link-destinations')
	assert.equal(destinations.textContent, '[2] https://example.invalid/invoice?x=1&y=2')
	assert(!view.descendants(view.get('mail-body')).some(({ tag }) => ['a', 'button'].includes(tag)))
	assert(!view.messages.some(({ method }) => method === 'ui/open-link' || method === 'tools/call'))
})

test('missing capabilities, invisible targets and invalid part IDs leave no corresponding actions', { skip }, async () => {
	const textOnly = await startReadView(html(), detail(), { message: { image: {} } })
	assert.equal(textOnly.get('mail-reply'), undefined)
	assert.equal(textOnly.get('mail-save-0'), undefined)
	assert.equal(textOnly.get('mail-back'), undefined)
	for (const hidden of ['\u200B', '\u202E', '\u2028', '\u{E0041}', '\uFFFD']) {
		const view = await startReadView(html(), detail({ subject: 'Budget' + hidden }), allTools)
		assert(view.get('mail-body'))
		assert.equal(view.get('mail-reply'), undefined)
		assert.equal(view.get('mail-save-0'), undefined)
		assert.equal(sent(view).length, 0)
	}
	const view = await startReadView(html(), detail({ attachments: [
		{ ...message.attachments[0], canRequest: false }, { ...message.attachments[0], id: '2\n' },
	] }), allTools)
	assert(view.get('mail-reply'))
	assert.equal(view.get('mail-save-0'), undefined)
	assert.equal(view.get('mail-save-1'), undefined)
})

test('Persian and joined emoji stay visible while invisible target characters suppress actions', { skip }, async () => {
	const persian = 'می\u200Cخواهم'
	const family = '👨\u200D👩\u200D👧'
	for (const subject of [persian, family]) {
		const view = await startReadView(html(), detail({ subject, body: { text: persian + '\n' + family } }), allTools)
		assert.equal(view.get('mail-heading').textContent, subject)
		assert.equal(view.get('mail-body').textContent, persian + '\n' + family)
		assert.equal(view.get('mail-reply'), undefined)
		assert.equal(view.get('mail-forward'), undefined)
		assert.equal(view.get('mail-save-0'), undefined)
		assert.equal(sent(view).length, 0)
	}
})

test('an unnamed attachment shows its identifier literally', { skip }, async () => {
	const id = "$&$'$" + String.fromCharCode(96)
	const view = await startReadView(html(), detail({ attachments: [{ id, canRequest: false }] }), allTools)
	const label = view.descendants(view.get('mail-content')).find(({ className }) => className === 'mail-attachment-name')
	assert.equal(label.textContent, 'Attachment ' + id)
	assert.equal(view.get('mail-save-0'), undefined)
})

test('a cancelled read ignores a late result and an expired message button cannot target a replacement card', { skip }, async () => {
	const navigation = { tool: listTool, arguments: { mailbox_id: 5 } }
	const view = await startReadView(html(), page(navigation, [row]), allTools)
	view.press('mail-row-123')
	const oldRead = view.last.id
	view.deliver({ method: 'ui/notifications/tool-cancelled' })
	view.deliver({ id: oldRead, result: detail() })
	await turn()
	assert.equal(view.get('mail-status').textContent, 'Cancelled')
	assert.equal(view.get('mail-body'), undefined)
	view.press('mail-row-123')
	await replyToRead(view, { name: readTool, arguments: { message_id: 123 } }, detail())
	const stale = view.get('mail-reply')
	view.deliver({ method: 'ui/notifications/tool-input', params: { arguments: { message_id: 124 } } })
	view.deliver({ method: 'ui/notifications/tool-result', params: detail() })
	assert.equal(view.get('mail-body'), undefined)
	view.deliver({ method: 'ui/notifications/tool-result', params: detail({ id: 124 }) })
	stale.emit('click')
	assert.equal(sent(view).length, 0)
	view.press('mail-reply')
	assert.equal(view.last.params.content[0].text, 'I want to prepare a reply to email #124.')
})

test('an inbox without serverTools asks the user to open messages in chat in all four locales', { skip }, async () => {
	const notes = ['Ask in chat to open a message.', 'Peça no chat para abrir uma mensagem.',
		'Pide en el chat que abra un mensaje.', 'Bitte im Chat darum, eine Nachricht zu öffnen.']
	const inbox = page({ tool: listTool, arguments: { mailbox_id: 5 } }, [row], 'next')
	for (const [index, locale] of ['en', 'pt-BR', 'es', 'de'].entries()) {
		const view = await startReadView(html(), inbox, { message: { text: {} } }, locale)
		const note = view.descendants(view.get('mail-content')).find(({ className }) => className === 'mail-inbox-note mcp-muted')
		assert.equal(note.textContent, notes[index])
		assert.equal(view.get('mail-row-123').tag, 'div')
		assert.equal(view.get('mail-search'), undefined)
		assert.equal(view.get('mail-next'), undefined)
		view.get('mail-row-123').emit('click')
		assert(!view.messages.some(({ method }) => method === 'tools/call'))
	}
})

test('four locales translate all message controls and preserve data in visible user requests', { skip }, async () => {
	const labels = ['Reply', 'Responder', 'Responder', 'Antworten']
	const notes = ['Open a message to read it here.', 'Abra a mensagem para lê-la aqui.',
		'Abre un mensaje para leerlo aquí.', 'Öffne eine Nachricht, um sie hier zu lesen.']
	for (const [index, locale] of ['en', 'pt-BR', 'es', 'de'].entries()) {
		const view = await startReadView(html(), detail(), allTools, locale)
		assert.equal(view.get('mail-reply').textContent, labels[index])
		view.press('mail-save-0')
		assert.match(view.last.params.content[0].text, /2\.1.*123/)
		if (index > 0) assert.doesNotMatch(view.last.params.content[0].text, /I want to/)
		const inbox = await startReadView(html(), page({ tool: listTool, arguments: { mailbox_id: 5 } }, [row]), allTools, locale)
		assert(inbox.get('mail-content').textContent.includes(notes[index]))
	}
})
