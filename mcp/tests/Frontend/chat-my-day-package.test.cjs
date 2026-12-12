/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const assert = require('node:assert/strict')
const test = require('node:test')
const vm = require('node:vm')
const { extractMember } = require('./extract-bundle.cjs')

const archive = process.env.MCP_PACKAGE
const skip = archive === undefined ? 'MCP_PACKAGE is needed to exercise the installed HTML' : false
const trusted = { isTrusted: true }
const textMessages = { message: { text: {} } }

function mount(branding = { name: 'Example Cloud', accent: '#0082c9' }) {
	const html = extractMember(archive, 'mcp/js/mcp-chat-my-day.html')
	const script = html.match(/<script>([\s\S]*?)<\/script>/)[1]
	const sends = []
	const handlers = new Map()
	const timers = new Map()
	const styles = new Map()
	const host = { postMessage(message) { sends.push(structuredClone(message)) } }
	const window = {
		parent: host,
		addEventListener: (type, cb) => handlers.set(type, cb),
		removeEventListener: (type) => handlers.delete(type),
		matchMedia: () => ({ matches: false }),
		setTimeout(cb) { const id = Symbol(); timers.set(id, cb); return id },
		clearTimeout: (id) => timers.delete(id),
	}
	function node(tag) {
		const events = new Map()
		const attrs = new Map()
		let text = ''
		return {
			tag, id: '', hidden: false, disabled: false, className: '', dataset: {}, children: [],
			style: {
				setProperty: (key, value) => styles.set(key, value),
				removeProperty: (key) => styles.delete(key),
			},
			get textContent() { return text + this.children.map((child) => child.textContent).join(' ') },
			set textContent(value) { text = value == null ? '' : String(value); this.children = [] },
			append(...children) { this.children.push(...children) },
			replaceChildren(...children) { text = ''; this.children = []; this.append(...children) },
			setAttribute: (name, value) => attrs.set(name, value),
			getAttribute: (name) => attrs.get(name),
			addEventListener: (name, cb) => events.set(name, cb),
			click: (event) => events.get('click')?.(event),
		}
	}
	const root = node('html')
	root.lang = 'en'
	const body = node('body')
	const parents = [body]
	const translated = []
	const markup = html.split('<body>')[1].split('<template')[0]
	for (const [full, closing, tag, attrs] of markup.matchAll(/<(\/?)(\w+)\b([^>]*)>/g)) {
		if (closing) {
			if (parents.at(-1).tag === tag) parents.pop()
			continue
		}
		const child = node(tag)
		child.id = attrs.match(/\bid="([^"]+)"/)?.[1] ?? ''
		child.hidden = /\bhidden\b/.test(attrs)
		child.className = attrs.match(/\bclass="([^"]+)"/)?.[1] ?? ''
		const key = attrs.match(/data-i18n="([^"]+)"/)?.[1]
		if (key) {
			child.dataset.i18n = key
			child.dataset.i18nAttribute = attrs.match(/data-i18n-attribute="([^"]+)"/)?.[1]
			translated.push(child)
		}
		parents.at(-1).append(child)
		if (!['img', 'path'].includes(tag) && !full.endsWith('/>')) parents.push(child)
	}
	for (const [id, value] of [
		['mcp-translations', html.match(/id="mcp-translations">([^<]*)<\/script>/)[1]],
		['mcp-branding', JSON.stringify(branding)],
	]) {
		const el = node('script')
		el.id = id
		el.textContent = value
		body.append(el)
	}
	const walk = (parent) => parent.children.flatMap((child) => [child, ...walk(child)])
	const get = (id) => walk(body).find((item) => item.id === id)
	const document = {
		body, documentElement: root, createElement: node, getElementById: get,
		querySelectorAll: () => translated,
	}
	const getComputedStyle = () => ({ getPropertyValue: () => root.dataset.theme === 'dark' ? '#171717' : '#ffffff' })
	vm.runInNewContext(script, { window, document, getComputedStyle })
	const deliver = (payload, source = host) => handlers.get('message')?.({ source, data: { jsonrpc: '2.0', ...payload } })
	const notify = (method, params, source) => deliver({ method: 'ui/notifications/' + method, params }, source)
	async function initialize(hostContext = { locale: 'en', theme: 'light' }, hostCapabilities = textMessages) {
		const init = sends.at(-1)
		assert.equal(init.method, 'ui/initialize')
		deliver({ id: init.id, result: { protocolVersion: '2026-01-26', hostCapabilities, hostContext } })
		await new Promise(setImmediate)
	}
	return {
		html, root, get, sends, styles, deliver, notify, initialize,
		timeout() { for (const [id, cb] of timers) { timers.delete(id); cb() } },
	}
}

function sampleResult(overrides = {}) {
	return {
		content: [{ type: 'text', text: '{}' }],
		structuredContent: {
			myDay: {
				date: '2026-12-12',
				timeZone: 'America/Sao_Paulo',
				calendar: {
					available: true,
					count: 3,
					truncated: false,
					events: [
						{ start: '2026-12-12T12:00:00Z', end: '2026-12-12T12:30:00Z', allDay: false, calendarName: 'Work', color: '#0082c9', availability: 'busy', redacted: false, summary: 'Daily TI', informative: false, participates: false },
						{ start: '2026-12-12T16:30:00Z', end: '2026-12-12T17:30:00Z', allDay: false, calendarName: 'Work', color: '#0082c9', availability: 'busy', redacted: false, summary: 'Reunião comercial', informative: false, participates: true },
						{ start: '2026-12-12T19:00:00Z', end: '2026-12-12T19:30:00Z', allDay: false, calendarName: 'Team', color: null, availability: 'busy', redacted: true },
					],
				},
				tasks: {
					available: true,
					overdueCount: 1,
					todayCount: 2,
					truncated: false,
					tasks: [
						{ summary: 'Enviar relatório mensal', due: '2026-12-10', allDay: true, overdue: true, priority: 1, calendarName: 'Work' },
						{ summary: 'Revisar contrato', due: '2026-12-12T20:00:00Z', allDay: false, overdue: false, priority: 5, calendarName: 'Work' },
						{ summary: 'Ligar para cliente', due: '2026-12-12', allDay: true, overdue: false, priority: 0, calendarName: 'Work' },
					],
				},
				mail: {
					available: true,
					unreadCount: 12,
					countExact: true,
					truncated: true,
					messages: [
						{ sender: 'Fornecedor Exemplo', subject: 'Fatura de dezembro', date: '2026-12-12T11:12:00Z' },
						{ sender: 'Ana Souza', subject: 'Planejamento', date: '2026-12-11T18:00:00Z' },
					],
				},
				talk: {
					available: true,
					unreadConversations: 2,
					conversationsExact: true,
					mentionCount: 2,
					mentionScanLimited: false,
					truncated: false,
					conversations: [
						{ roomName: 'Equipe TI', unreadCount: 3, mentions: 2, inspected: true, author: 'Bruno', preview: '@alice pode revisar?' },
						{ roomName: 'Ana', unreadCount: 1, mentions: 0, inspected: true, author: null, preview: null },
					],
				},
				...overrides,
			},
		},
	}
}

test('My Day renders all four blocks, AV-1 participation, redacted events and CSP', { skip }, async () => {
	const view = mount()
	assert.match(view.html, /connect-src 'none'; img-src data:/)
	assert.doesNotMatch(view.html, /\bfetch\s*\(|<(?:script|img)[^>]+src="https?:/i)
	await view.initialize({ locale: 'pt-BR', theme: 'dark' }, textMessages)
	view.notify('tool-result', sampleResult())

	assert.equal(view.root.dataset.theme, 'dark')
	assert.equal(view.get('myday-header').hidden, false)
	assert.equal(view.get('myday-grid').hidden, false)
	assert.match(view.get('myday-date').textContent, /12 de dezembro/)
	assert.equal(view.get('myday-zone').textContent, 'America/Sao_Paulo')
	assert.equal(view.get('myday-calendar-count').textContent, '3')
	assert.match(view.get('myday-calendar-body').textContent, /Daily TI/)
	assert.match(view.get('myday-calendar-body').textContent, /Reunião comercial.*Você participa/)
	assert.match(view.get('myday-calendar-body').textContent, /Evento sem detalhes/)
	assert.equal(view.get('myday-tasks-count').textContent, '3')
	assert.match(view.get('myday-tasks-body').textContent, /atrasada.*Enviar relatório mensal/)
	assert.match(view.get('myday-tasks-body').textContent, /17:00.*Revisar contrato/)
	assert.match(view.get('myday-tasks-body').textContent, /hoje.*Ligar para cliente/)
	assert.equal(view.get('myday-mail-count').textContent, '12')
	assert.match(view.get('myday-mail-body').textContent, /08:12.*Fornecedor Exemplo — Fatura de dezembro/)
	assert.match(view.get('myday-mail-body').textContent, /ontem.*Ana Souza — Planejamento/)
	assert.equal(view.get('myday-talk-count').textContent, '2 menções')
	assert.match(view.get('myday-talk-body').textContent, /Equipe TI.*Bruno: @alice pode revisar\?/)
	assert.match(view.get('myday-talk-body').textContent, /Ana.*1 mensagem não lida/)
	assert.doesNotMatch(view.get('myday-talk-body').textContent, /verificadas apenas/)
})

test('Talk bounded mention scan never claims zero mentions and adds the disclosure note', { skip }, async () => {
	const view = mount()
	await view.initialize({ locale: 'pt-BR', theme: 'light' }, textMessages)
	view.notify('tool-result', sampleResult({
		talk: {
			available: true, unreadConversations: 10, conversationsExact: false,
			mentionCount: 0, mentionScanLimited: true, truncated: true,
			conversations: [{ roomName: 'Geral', unreadCount: 12, mentions: 0, inspected: true, author: 'Carla', preview: 'Oi' }],
		},
	}))
	assert.equal(view.get('myday-talk-count').textContent, '10+ não lidas')
	assert.doesNotMatch(view.get('myday-talk-count').textContent, /0 menç|nenhuma menç/i)
	assert.match(view.get('myday-talk-body').textContent, /Menções verificadas apenas nas mensagens não lidas recentes\./)

	view.notify('tool-result', sampleResult({
		talk: {
			available: true, unreadConversations: 7, conversationsExact: true,
			mentionCount: 3, mentionScanLimited: true, truncated: true,
			conversations: [{ roomName: 'Geral', unreadCount: 8, mentions: 3, inspected: true, author: 'Carla', preview: '@alice' }],
		},
	}))
	assert.equal(view.get('myday-talk-count').textContent, '3+ menções')
})

test('unavailable blocks show Not available and hide their action links', { skip }, async () => {
	const view = mount()
	await view.initialize({ locale: 'en', theme: 'light' }, textMessages)
	view.notify('tool-result', sampleResult({
		mail: { available: false },
		talk: { available: false },
	}))
	assert.equal(view.get('myday-open-calendar').hidden, false)
	assert.equal(view.get('myday-open-tasks').hidden, false)
	assert.equal(view.get('myday-open-mail').hidden, true)
	assert.equal(view.get('myday-open-talk').hidden, true)
	assert.equal(view.get('myday-mail-count').hidden, true)
	assert.equal(view.get('myday-mail-body').textContent, 'Not available')
	assert.equal(view.get('myday-talk-body').textContent, 'Not available')
	await view.get('myday-open-mail').click(trusted)
	assert.equal(view.sends.filter(({ method }) => method === 'ui/message').length, 0)
})

test('View links require message.text, trusted clicks and send simple localized requests without IDs', { skip }, async () => {
	const expected = [
		['en', 'Show my calendar for today', 'Show my tasks', 'Show my inbox', 'Show my unread Talk conversations'],
		['pt-BR', 'Quero ver a agenda de hoje', 'Quero ver as minhas tarefas', 'Quero ver a minha caixa de entrada', 'Quero ver as minhas conversas não lidas no Talk'],
		['es', 'Quiero ver la agenda de hoy', 'Quiero ver mis tareas', 'Quiero ver mi bandeja de entrada', 'Quiero ver mis conversaciones no leídas en Talk'],
		['de', 'Zeig mir meinen Kalender für heute', 'Zeig mir meine Aufgaben', 'Zeig mir meinen Posteingang', 'Zeig mir meine ungelesenen Talk-Unterhaltungen'],
	]
	for (const [locale, calMsg, tasksMsg, mailMsg, talkMsg] of expected) {
		const view = mount()
		await view.initialize({ locale, theme: 'light' }, { message: { image: {} } })
		view.notify('tool-result', sampleResult())
		for (const id of ['myday-open-calendar', 'myday-open-tasks', 'myday-open-mail', 'myday-open-talk']) {
			assert.equal(view.get(id).hidden, true)
			await view.get(id).click(trusted)
		}
		assert.equal(view.sends.filter(({ method }) => method === 'ui/message').length, 0)

		const withMsg = mount()
		await withMsg.initialize({ locale, theme: 'light' }, textMessages)
		withMsg.notify('tool-result', sampleResult())
		await withMsg.get('myday-open-calendar').click({ isTrusted: false })
		await withMsg.get('myday-open-calendar').click()
		assert.equal(withMsg.sends.filter(({ method }) => method === 'ui/message').length, 0)

		for (const [key, want] of [['calendar', calMsg], ['tasks', tasksMsg], ['mail', mailMsg], ['talk', talkMsg]]) {
			const pending = withMsg.get('myday-open-' + key).click(trusted)
			const req = withMsg.sends.at(-1)
			assert.equal(req.method, 'ui/message')
			assert.deepEqual(req.params, { role: 'user', content: [{ type: 'text', text: want }] })
			assert.equal(withMsg.get('myday-open-' + key).disabled, true)
			withMsg.deliver({ id: req.id, result: {} })
			await pending
			assert.equal(withMsg.get('myday-open-' + key).disabled, false)
		}
		assert.equal(withMsg.sends.some(({ method }) => method === 'tools/call' || method === 'ui/update-model-context'), false)
	}
})

test('explicit refusal re-enables, timeout locks, cancellation and errors degrade safely', { skip }, async () => {
	const view = mount()
	await view.initialize({ locale: 'en', theme: 'light' }, textMessages)
	view.notify('tool-result', sampleResult())

	const refused = view.get('myday-open-mail').click(trusted)
	view.deliver({ id: view.sends.at(-1).id, error: { code: -32000 } })
	await refused
	assert.equal(view.get('myday-open-mail').disabled, false)
	assert.match(view.get('myday-status').textContent, /refused the message/)

	const timedOut = view.get('myday-open-mail').click(trusted)
	view.timeout()
	await timedOut
	assert.equal(view.get('myday-open-mail').disabled, true)
	assert.match(view.get('myday-status').textContent, /Check the chat before trying again/)
	const countBefore = view.sends.length
	await view.get('myday-open-calendar').click(trusted)
	assert.equal(view.sends.length, countBefore)

	view.notify('tool-cancelled', {})
	assert.equal(view.get('myday-status').textContent, 'Cancelled')
	view.notify('tool-result', { isError: true, content: [{ type: 'text', text: 'Failed' }] })
	assert.equal(view.get('myday-grid').hidden, true)
	assert.equal(view.get('myday-unavailable').hidden, false)
})

test('partial coverage and a missing cache never render an exact empty state in any locale', { skip }, async () => {
	for (const locale of ['en', 'pt-BR', 'es', 'de']) {
		const view = mount()
		await view.initialize({ locale, theme: 'dark' }, textMessages)
		const empty = {
			calendar: { available: true, count: 0, events: [] },
			tasks: { available: true, overdueCount: 0, todayCount: 0, tasks: [] },
			mail: { available: true, countExact: true, unreadCount: 0, messages: [] },
			talk: { available: true, conversationsExact: true, unreadConversations: 0, conversations: [] },
		}
		view.notify('tool-result', sampleResult(empty))
		const keys = Object.keys(empty)
		const completeText = keys.map((key) => view.get('myday-' + key + '-body').textContent)
		view.notify('tool-result', sampleResult({
			calendar: { ...empty.calendar, truncated: true, scanLimited: true },
			tasks: { ...empty.tasks, truncated: true, scanLimited: true },
			mail: { ...empty.mail, countExact: false, unreadCount: null, messagesPartial: true },
			talk: { ...empty.talk, conversationsExact: false, mentionScanLimited: true },
		}))
		for (const [index, key] of keys.entries()) {
			assert.equal(view.get('myday-' + key + '-count').hidden, true)
			assert.notEqual(view.get('myday-' + key + '-body').textContent, completeText[index])
		}
		view.notify('tool-result', sampleResult({ mail: { ...empty.mail, unreadCount: 12, messagesPartial: true } }))
		assert.equal(view.get('myday-mail-count').textContent, '12')
		assert.notEqual(view.get('myday-mail-body').textContent, completeText[2])
	}
})

test('Mail and Talk preserve text shaping and markup as plain text', { skip }, async () => {
	const view = mount()
	await view.initialize({ locale: 'en', theme: 'light' }, textMessages)
	const sender = '\uFEFFAlice\u00AD'
	const subject = '\uFEFF<img src=x> 👩\u200D💻'
	const author = '\uFEFFBruno'
	const preview = '\uFEFFمی\u200Cروم\n\t<img src=x>'
	view.notify('tool-result', sampleResult({
		mail: { available: true, unreadCount: 1, countExact: true, messages: [{ sender, subject }] },
		talk: { available: true, unreadConversations: 1, conversationsExact: true, conversations: [{ roomName: 'Team', author, preview }] },
	}))
	assert.ok(view.get('myday-mail-body').textContent.includes(sender + ' — ' + subject))
	assert.ok(view.get('myday-talk-body').textContent.includes(author + ': ' + preview))
})
