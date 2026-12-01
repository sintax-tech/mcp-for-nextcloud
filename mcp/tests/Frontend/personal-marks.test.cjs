/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Behavioral tests of src/settings/my-marks.js (UI-SC), with Node's test runner and a minimal DOM. */
const { test } = require('node:test')
const assert = require('node:assert/strict')
const vm = require('node:vm')
const fs = require('node:fs')
const path = require('node:path')

class Element {
	constructor(tag) {
		this.tag = tag
		this.children = []
		this.attributes = {}
		this.listeners = {}
		this.hidden = false
		this._text = ''
		this._value = undefined
	}
	get value() { return this._value ?? (this.tag === 'select' ? (this.children[0]?.value ?? '') : '') }
	set value(value) { this._value = value }
	append(...children) { this.children.push(...children) }
	replaceChildren(...children) { this.children = []; this._text = ''; this.append(...children) }
	setAttribute(key, value) { this.attributes[key] = value }
	addEventListener(name, action) { this.listeners[name] = action }
	set textContent(value) { this._text = value; this.children = [] }
	get textContent() { return [this._text, ...this.children.map((child) => typeof child === 'string' ? child : child.textContent)].filter((s) => s !== '').join(' ') }
	all(predicate) { return this.children.flatMap((child) => typeof child === 'string' ? [] : [...(predicate(child) ? [child] : []), ...child.all(predicate)]) }
	button(text) { return this.all((node) => node.tag === 'button' && node.textContent === text) }
}
const tick = async () => { for (let i = 0; i < 20; i++) await new Promise(setImmediate) }

/** Loads the script against a fake server; returns the root and every request sent. */
async function page(handler) {
	const root = new Element('div')
	const requests = []
	const context = {
		document: { getElementById: (id) => id === 'mcp-my-marks' ? root : null, createElement: (tag) => new Element(tag) },
		OC: { generateUrl: (url) => url, requestToken: 'token' },
		t: (_, text, params = {}) => text.replace(/\{(\w+)\}/g, (match, key) => params[key] ?? match),
		URLSearchParams,
		Date,
		fetch: async (url, options) => {
			const request = { url, method: options.method, headers: options.headers, body: options.body ? JSON.parse(options.body) : null }
			requests.push(request)
			const [status, data] = handler(request)
			return { ok: status < 400, status, json: async () => data }
		},
	}
	vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../src/settings/my-marks.js'), 'utf8'), context)
	await tick()
	return { root, requests }
}
const marks = { revision: '7', items: [
	{ id: 'm1', kind: 'card', createdAt: 1, found: true, title: 'Salary review', context: 'HR' },
	{ id: 'm2', kind: 'occurrence', createdAt: 1, found: false, title: null, context: null },
], page: 1, pageSize: 50, hasMore: false }
function server(overrides = {}) {
	return (request) => {
		for (const [prefix, answer] of Object.entries(overrides)) {
			if ((request.method + ' ' + request.url).startsWith(prefix)) return typeof answer === 'function' ? answer(request) : answer
		}
		if (request.url.startsWith('/apps/mcp/api/my/marks/references')) return [200, { revision: '7', items: [], page: 1, pageSize: 50, hasMore: false }]
		if (request.url === '/apps/mcp/api/my/marks/candidates/card') return [200, { items: [{ boardId: '3', title: 'Board' }], nextCursor: null }]
		if (request.url.startsWith('/apps/mcp/api/my/marks/candidates/card?')) return [200, { items: [
			{ cardId: '10', title: 'Free card', stackTitle: 'To do', markedByYou: false, protectedByAdministrator: false },
			{ cardId: '11', title: 'Admin card', stackTitle: 'To do', markedByYou: false, protectedByAdministrator: true },
		], nextCursor: null }]
		return [200, marks]
	}
}

test('the list shows the owner\'s marks; an item no longer readable has no title', async () => {
	const { root, requests } = await page(server())
	const text = root.textContent
	assert.match(text, /Card: Salary review · HR/)
	assert.match(text, /Occurrence: An item that no longer exists or that you can no longer open/)
	assert.ok(requests.every((request) => request.headers.requesttoken === 'token'), 'CSRF token on every call')
	assert.ok(requests.every((request) => !/[?&]uid=/.test(request.url)), 'the page never names a user')
})

test('an unreadable list is said so, never shown as empty', async () => {
	const { root } = await page(server({ 'GET /apps/mcp/api/my/marks?': [503, { error: 'Unavailable' }] }))
	assert.match(root.textContent, /Your marks cannot be read right now/)
	assert.doesNotMatch(root.textContent, /You have not hidden any item/)
})

test('"Protected by the administrator" has no button; a free card is marked with the loaded revision', async () => {
	const { root, requests } = await page(server({ 'POST /apps/mcp/api/my/marks': [200, { revision: '8', receiptId: 'r1', changed: true }] }))
	root.all((node) => node.tag === 'button' && node.textContent === 'Search')[0].listeners.click()
	await tick()
	const rows = root.all((node) => node.tag === 'li' && /card/.test(node.textContent))
	const admin = rows.find((row) => /Admin card/.test(row.textContent))
	assert.match(admin.textContent, /Protected by the administrator/)
	assert.equal(admin.button('Hide from my MCP clients').length, 0)
	const free = rows.find((row) => /Free card/.test(row.textContent))
	free.button('Hide from my MCP clients')[0].listeners.click()
	await tick()
	const sent = requests.find((request) => request.method === 'POST' && request.url === '/apps/mcp/api/my/marks')
	assert.deepEqual(sent.body, { expectedRevision: '7', kind: 'card', cardId: '10' })
	assert.equal(root.button('Undo').length, 1)
})

test('a stale revision reloads the list and says so', async () => {
	const { root, requests } = await page(server({ 'DELETE /apps/mcp/api/my/marks/m1': [409, { error: 'Conflict' }] }))
	root.button('Show to my MCP clients again')[0].listeners.click()
	await tick()
	assert.match(root.textContent, /Your marks changed in the meantime/)
	assert.equal(requests.filter((request) => request.method === 'GET' && request.url.startsWith('/apps/mcp/api/my/marks?')).length, 2)
})
