/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const assert = require('node:assert/strict')
const test = require('node:test')
const vm = require('node:vm')
const examples = require('../fixtures/chat-plan/examples.json')
const { extractMember } = require('./extract-bundle.cjs')

const archive = process.env.MCP_PACKAGE
const skip = archive === undefined ? 'MCP_PACKAGE is needed to exercise the installed HTML' : false

class Element {
	constructor(text = '') {
		this.textContent = text
		this.children = []
		this.dataset = {}
		this.hidden = true
	}
	append(...children) { this.children.push(...children) }
	replaceChildren() { this.children = [] }
	addEventListener(_event, callback) { this.click = callback }
	focus() { this.focused = true }
	get text() { return this.textContent + this.children.map((child) => child.text).join(' ') }
}

/** Load the package's classic script with a sandbox parent and the supported DOM operations. */
function mount(brand = { name: 'Studio Cloud', accent: '#ffeb3b' }) {
	const html = extractMember(archive, 'mcp/js/mcp-chat-plan.html')
	const script = html.match(/<script>([\s\S]*?)<\/script>/)[1]
	const sends = []
	const events = new Map()
	const styles = new Map()
	const host = { postMessage(message) { sends.push(structuredClone(message)) } }
	const window = {
		parent: host,
		addEventListener: (type, listener) => events.set(type, listener),
		removeEventListener: (type) => events.delete(type),
		matchMedia: () => ({ matches: false }),
		setTimeout,
		clearTimeout,
	}
	const ids = new Map(Array.from(html.matchAll(/\bid="([^"]+)"(?:[^>]*data-i18n="([^"]+)")?/g), (match) => {
		const element = new Element(match[2])
		if (match[2]) element.dataset.i18n = match[2]
		element.hidden = /<[^>]* hidden\b/.test(html.slice(html.lastIndexOf('<', match.index), html.indexOf('>', match.index)))
		return [match[1], element]
	}))
	const node = (id) => ids.get(id)
	node('mcp-translations').textContent = html.match(/id="mcp-translations">([^<]*)<\/script>/)[1]
	node('mcp-branding').textContent = JSON.stringify(brand)
	const documentElement = {
		dataset: {},
		style: {
			setProperty: (key, value) => styles.set(key, value),
			removeProperty: (key) => styles.delete(key),
		},
	}
	const document = {
		documentElement, getElementById: node, createElement: () => new Element(),
		querySelectorAll: () => [...ids.values()].filter((element) => element.dataset.i18n),
	}
	const getComputedStyle = () => ({ getPropertyValue: () => documentElement.dataset.theme === 'dark' ? '#171717' : '#ffffff' })
	vm.runInNewContext(script, { window, document, getComputedStyle })
	function deliver(payload, source = host) {
		events.get('message')?.({ source, data: { jsonrpc: '2.0', ...payload } })
	}
	function notify(method, params, source) {
		deliver({ method: 'ui/notifications/' + method, params }, source)
	}
	async function initialize(hostContext) {
		const init = sends.at(-1)
		assert.equal(init.method, 'ui/initialize')
		deliver({ id: init.id, result: { protocolVersion: '2026-01-26', hostCapabilities: { serverTools: {} }, hostContext } })
		await Promise.resolve()
		await Promise.resolve()
		assert.equal(sends.at(-1).method, 'ui/notifications/initialized')
	}
	return { html, documentElement, styles, sends, node, notify, initialize }
}

test('packaged plan card renders the visible structured diff and preserves the text fallback', { skip }, async () => {
	const view = mount()
	const before = structuredClone(examples['text-edit'])
	assert.match(view.html, /connect-src 'none'; img-src data:/)
	assert.doesNotMatch(view.html, /\bfetch\s*\(|<(?:script|img)[^>]+src="https?:/i)
	await view.initialize({ locale: 'en', theme: 'light' })
	view.notify('tool-input', { arguments: { path: '/hidden' } })
	assert.equal(view.node('mcp-plan-card').hidden, true)
	view.notify('tool-result', before, {})
	assert.equal(view.node('mcp-plan-card').hidden, true)
	view.notify('tool-result', before)
	assert.equal(view.node('mcp-plan-card').hidden, false)
	assert.equal(view.node('mcp-plan-title').text, 'Edit file')
	const rows = view.node('mcp-plan-rows').text
	for (const text of ['Workshop.md', 'Before', '10:00 in Room A', 'After', '10:30 in Room B', 'Affected people', 'Studio', '/MCP backups']) {
		assert.ok(rows.includes(text), text)
	}
	assert.doesNotMatch(rows, /\*\*|\/hidden/)
	assert.equal(view.node('mcp-plan-instruction').hidden, false)
	assert.equal(view.node('mcp-plan-pages').hidden, true)
	assert.deepEqual(before, examples['text-edit'])
	assert.deepEqual(view.sends.map((message) => message.method), ['ui/initialize', 'ui/notifications/initialized'])
})

test('spreadsheet uses local paging and reports omitted rows without sending host actions', { skip }, async () => {
	const view = mount()
	await view.initialize({ locale: 'en', theme: 'light' })
	view.notify('tool-result', examples.spreadsheet)
	const visible = () => view.node('mcp-plan-rows').text
	assert.match(visible(), /B2.*120.*145/)
	assert.doesNotMatch(visible(), /B9/)
	assert.equal(view.node('mcp-plan-truncated').hidden, false)
	assert.match(view.node('mcp-plan-truncated').text, /12/)
	assert.equal(view.node('mcp-plan-page').text, 'Page 1 of 2')
	view.node('mcp-plan-next').click()
	assert.equal(view.node('mcp-plan-page').text, 'Page 2 of 2')
	assert.match(visible(), /B9/)
	assert.doesNotMatch(visible(), /B2/)
	assert.equal(view.node('mcp-plan-next').disabled, true)
	assert.equal(view.node('mcp-plan-prev').focused, true)
	view.node('mcp-plan-prev').click()
	assert.equal(view.node('mcp-plan-page').text, 'Page 1 of 2')
	assert.equal(view.sends.length, 2)
})

test('host locale and theme set all card controls and instance accent keeps contrast', { skip }, async () => {
	const view = mount()
	await view.initialize({ locale: 'en', theme: 'light' })
	view.notify('tool-result', examples.event)
	assert.equal(view.styles.get('--mcp-accent'), 'var(--mcp-text)')
	assert.equal(view.node('mcp-brand-name').text, 'Studio Cloud')
	for (const [locale, confirmation, state] of [
		['en', 'To confirm, reply in the chat.', 'Proposed change'],
		['pt-BR', 'Para confirmar, responda no chat.', 'Alteração proposta'],
		['es', 'Para confirmar, responde en el chat.', 'Cambio propuesto'],
		['de', 'Antworte zur Bestätigung im Chat.', 'Vorgeschlagene Änderung'],
	]) {
		view.notify('host-context-changed', { locale, theme: 'dark', styles: { variables: { '--font-sans': 'Inter' } } })
		assert.equal(view.documentElement.dataset.theme, 'dark')
		assert.equal(view.documentElement.lang, locale)
		assert.equal(view.node('mcp-view-title').text, state)
		assert.equal(view.node('mcp-plan-instruction').text, confirmation)
		assert.equal(view.styles.get('--mcp-accent'), '#ffeb3b')
		assert.equal(view.styles.get('--font-sans'), 'Inter')
	}
})

test('cancellation clears the card and a subsequent receipt has no confirmation instruction', { skip }, async () => {
	const view = mount()
	await view.initialize({ locale: 'en' })
	view.notify('tool-result', examples.deletion)
	assert.match(view.node('mcp-plan-rows').text, /Warnings.*Recovery is not guaranteed/)
	view.notify('tool-cancelled', { reason: 'cancelled' })
	assert.equal(view.node('mcp-plan-card').hidden, true)
	assert.equal(view.node('mcp-plan-unavailable').hidden, false)
	assert.equal(view.node('mcp-plan-rows').text, '')
	view.notify('tool-result', examples.deletion)
	assert.equal(view.node('mcp-plan-card').hidden, true)
	view.notify('tool-input', { arguments: {} })
	view.notify('tool-result', examples.receipt)
	assert.equal(view.node('mcp-plan-card').hidden, false)
	assert.equal(view.node('mcp-view-title').text, 'Execution receipt')
	assert.equal(view.node('mcp-plan-instruction').hidden, true)
	assert.match(view.node('mcp-plan-rows').text, /Workshop.md.bak/)
	view.notify('tool-result', { isError: true, ...examples.receipt })
	assert.equal(view.node('mcp-plan-card').hidden, true)
})

test('receipt uses localized headings and the server-localized Calendar interval in all four languages', { skip }, async () => {
	for (const [locale, state, label, interval] of [
		['en', 'Execution receipt', 'When', 'Thu, Mar 12, 2026, 9:00 AM–10:00 AM (America/Sao_Paulo)'],
		['pt-BR', 'Recibo da operação', 'Quando', 'qui, 12 de mar. de 2026, 09:00–10:00 (America/Sao_Paulo)'],
		['es', 'Comprobante de la operación', 'Cuándo', 'jue, 12 mar 2026, 9:00–10:00 (America/Sao_Paulo)'],
		['de', 'Ausführungsbeleg', 'Wann', 'Do, 12.03.2026, 09:00–10:00 (America/Sao_Paulo)'],
	]) {
		const view = mount()
		await view.initialize({ locale })
		const receipt = structuredClone(examples.receipt)
		receipt.structuredContent.writeCard.rows = [{ kind: 'field', label, text: interval }]
		view.notify('tool-result', receipt)
		assert.equal(view.node('mcp-view-title').text, state)
		assert.equal(view.node('mcp-plan-instruction').hidden, true)
		assert.ok(view.node('mcp-plan-rows').text.includes(label))
		assert.ok(view.node('mcp-plan-rows').text.includes(interval))
	}
})

test('absent, refused and empty cards point to the chat fallback', { skip }, async () => {
	const view = mount()
	await view.initialize({ locale: 'en' })
	const empty = structuredClone(examples.receipt)
	empty.structuredContent.writeCard.rows = []
	for (const result of [empty, { ...examples.receipt, isError: true }, { content: examples.receipt.content }]) {
		view.notify('tool-result', examples.receipt)
		assert.equal(view.node('mcp-plan-card').hidden, false)
		view.notify('tool-result', result)
		assert.equal(view.node('mcp-plan-card').hidden, true)
		assert.equal(view.node('mcp-plan-rows').text, '')
		assert.equal(view.node('mcp-plan-unavailable').hidden, false)
		assert.equal(view.node('mcp-plan-unavailable').text, 'The card is unavailable. Check the response in the chat.')
	}
})
