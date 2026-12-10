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

/** A sandbox proxy and the DOM nodes of the packaged diagnostic. */
function mount(branding = {}) {
	const html = extractMember(archive, 'mcp/js/mcp-chat-status.html')
	const dictionary = html.match(/id="mcp-translations">([^<]*)<\/script>/)[1]
	const script = html.match(/<script>([\s\S]*?)<\/script>/)[1]
	const sends = []
	const events = new Map()
	const customProperties = new Map()
	const host = { postMessage(payload, origin) {
		assert.equal(origin, '*')
		sends.push(structuredClone(payload))
	} }
	const window = {
		parent: host,
		addEventListener: (type, fn) => events.set(type, fn),
		removeEventListener: (type) => events.delete(type),
		matchMedia: () => ({ matches: false }),
		setTimeout,
		clearTimeout,
	}
	const root = {
		dataset: {},
		style: {
			setProperty: (name, value) => customProperties.set(name, value),
			removeProperty: (name) => customProperties.delete(name),
		},
	}
	const title = { dataset: { i18n: 'MCP connection status' } }
	const label = { dataset: { i18n: 'Check again' } }
	const button = { addEventListener(_event, fn) { this.click = fn } }
	const brandName = {}
	const brandLogo = { hidden: true }
	const status = {}
	const states = {
		pending: 'Checking the MCP connection…',
		available: 'MCP connection available',
		unavailable: 'Could not check the MCP connection.',
	}
	const nodes = new Map([
		['mcp-translations', { textContent: dictionary }],
		['mcp-branding', { textContent: JSON.stringify(branding) }],
		['mcp-brand-name', brandName],
		['mcp-brand-logo', brandLogo],
		['mcp-view-title', title],
		['mcp-status-check', button],
		['mcp-status-text', status],
		['mcp-status-states', { content: { querySelector: (selector) => ({
			dataset: { i18n: states[selector.split('"')[1]] },
		}) } }],
	])
	const document = {
		documentElement: root,
		querySelectorAll: () => [title, label],
		getElementById: (name) => nodes.get(name),
	}
	const getComputedStyle = () => ({
		getPropertyValue: () => root.dataset.theme === 'dark' ? '#171717' : '#ffffff',
	})
	const context = vm.createContext({ window, document, getComputedStyle })
	vm.runInContext(script, context)
	return {
		html, sends, context, root, title, label, button, status, brandName, brandLogo, customProperties,
		deliver(payload, source = host) {
			events.get('message')?.({ source, data: { jsonrpc: '2.0', ...payload } })
		},
	}
}

async function initialize(view, hostContext) {
	const init = view.sends.at(-1)
	assert.equal(init.method, 'ui/initialize')
	assert.equal(init.params.protocolVersion, '2026-01-26')
	assert.deepEqual(init.params.appCapabilities.availableDisplayModes, ['inline'])
	const result = { protocolVersion: '2026-01-26', hostCapabilities: { serverTools: {} }, hostContext }
	view.deliver({ id: init.id, result }, {})
	assert.equal(view.sends.length, 1)
	view.deliver({ id: init.id, result })
	await Promise.resolve()
	await Promise.resolve()
	assert.equal(view.sends.at(-1).method, 'ui/notifications/initialized')
}

const result = { content: [{ type: 'text', text: 'MCP endpoint available' }] }

test('packaged view completes initialization, renders status, and calls the read-only diagnostic', { skip }, async () => {
	const view = mount()
	assert.match(view.html, /connect-src 'none'; img-src data:/)
	assert.doesNotMatch(view.html, /\bfetch\s*\(|<(?:script|img)[^>]+src="https?:/i)
	await initialize(view, { locale: 'pt-BR', theme: 'dark', styles: { variables: { '--font-sans': 'Inter, sans-serif' } } })
	assert.equal(view.root.dataset.theme, 'dark')
	assert.equal(view.root.lang, 'pt-BR')
	assert.equal(view.title.textContent, 'Status da conexão MCP')
	assert.equal(view.customProperties.get('--font-sans'), 'Inter, sans-serif')
	view.deliver({ method: 'ui/notifications/tool-input', params: { arguments: {} } })
	view.deliver({ method: 'ui/notifications/tool-result', params: result })
	assert.equal(view.status.textContent, 'Conexão MCP disponível')
	const pending = view.button.click()
	const call = view.sends.at(-1)
	assert.equal(call.method, 'tools/call')
	assert.deepEqual(call.params, { name: 'mcp_status', arguments: {} })
	view.deliver({ id: call.id, result })
	await pending
	assert.equal(view.status.textContent, 'Conexão MCP disponível')
	view.deliver({ method: 'ui/notifications/host-context-changed', params: { theme: 'light', locale: 'es-MX' } })
	assert.equal(view.root.dataset.theme, 'light')
	assert.equal(view.label.textContent, 'Comprobar de nuevo')
	view.deliver({ method: 'ui/notifications/host-context-changed', params: { locale: 'de-DE' } })
	assert.equal(view.label.textContent, 'Erneut prüfen')
	view.deliver({ method: 'ui/notifications/host-context-changed', params: { locale: 'ja-JP' } })
	assert.equal(view.label.textContent, 'Check again')
	view.deliver({ method: 'ui/resource-teardown', id: 'close' })
	assert.deepEqual(view.sends.at(-1), { jsonrpc: '2.0', id: 'close', result: {} })
})

test('the packaged diagnostic can retry after tool cancellation', { skip }, async () => {
	const view = mount()
	await initialize(view, { locale: 'en', theme: 'light' })
	const cancellation = { method: 'ui/notifications/tool-cancelled', params: { reason: 'cancelled' } }

	assert.equal(view.button.disabled, true)
	view.deliver(cancellation, {})
	assert.equal(view.button.disabled, true)
	view.deliver(cancellation)
	assert.equal(view.status.textContent, 'Could not check the MCP connection.')
	assert.equal(view.button.disabled, false)

	const abandoned = view.button.click()
	const firstCall = view.sends.at(-1)
	assert.equal(firstCall.method, 'tools/call')
	view.deliver(cancellation)
	const retry = view.button.click()
	const secondCall = view.sends.at(-1)
	assert.notEqual(firstCall.id, secondCall.id)
	view.deliver({ id: firstCall.id, result })
	await abandoned
	assert.equal(view.button.disabled, true)
	assert.equal(view.status.textContent, 'Checking the MCP connection…')
	view.deliver({ id: secondCall.id, result })
	await retry
	assert.equal(view.status.textContent, 'MCP connection available')
	assert.equal(view.button.disabled, false)
})

test('the bridge forwards only declared tool names and supports host messages and model context', { skip }, async () => {
	const view = mount()
	await initialize(view, { theme: 'light' })
	view.deliver({ method: 'ui/resource-teardown', id: 'first-view' })
	view.context.capture = (event) => { view.captured = structuredClone(event) }
	const bridge = vm.runInContext("createMcpAppBridge({name:'Test', version:'1', tools:[], onContext() {}, onInput: capture})", view.context)
	const connecting = bridge.connect()
	const init = view.sends.at(-1)
	view.deliver({ id: init.id, result: { protocolVersion: '2026-01-26', hostCapabilities: {} } })
	await connecting
	view.deliver({ method: 'ui/notifications/tool-input', params: { arguments: { example: true } } })
	assert.deepEqual(view.captured, { example: true })
	await assert.rejects(bridge.callTool('files_delete', { confirm: true }), /unavailable to this view/)
	assert.equal(view.sends.at(-1).method, 'ui/notifications/initialized')
	const message = bridge.sendMessage([{ type: 'text', text: 'Hello' }])
	assert.equal(view.sends.at(-1).method, 'ui/message')
	assert.equal(view.sends.at(-1).params.role, 'user')
	view.deliver({ id: view.sends.at(-1).id, result: {} })
	await message
	const update = bridge.updateModelContext({ structuredContent: { selection: 'example' } })
	assert.equal(view.sends.at(-1).method, 'ui/update-model-context')
	assert.deepEqual(view.sends.at(-1).params, { structuredContent: { selection: 'example' } })
	view.deliver({ id: view.sends.at(-1).id, result: {} })
	await update
})

test('a light accent falls back on a light chat, and the native logo is an embedded image', { skip }, async () => {
	const logo = 'data:image/png;base64,aW1hZ2U='
	const view = mount({ name: 'Cloud team', accent: '#ffeb3b', logo })
	await initialize(view, { theme: 'light' })
	assert.equal(view.brandName.textContent, 'Cloud team')
	assert.equal(view.brandLogo.src, logo)
	assert.equal(view.brandLogo.hidden, false)
	assert.equal(view.customProperties.get('--mcp-accent'), 'var(--mcp-text)')
	view.deliver({ method: 'ui/notifications/host-context-changed', params: { theme: 'dark' } })
	assert.equal(view.customProperties.get('--mcp-accent'), '#ffeb3b')
	const withoutLogo = mount({ name: 'Other cloud' })
	await initialize(withoutLogo, { theme: 'light' })
	assert.equal(withoutLogo.brandName.textContent, 'Other cloud')
	assert.equal(withoutLogo.brandLogo.hidden, true)
})
