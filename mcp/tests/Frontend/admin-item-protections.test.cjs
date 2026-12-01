/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Behavioral tests of src/admin/protection/item-protections.js (UI-SC), with Node's test runner and a minimal DOM. */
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
	byId(id) { return this.all((node) => node.id === id)[0] }
}
const tick = async () => { for (let i = 0; i < 20; i++) await new Promise(setImmediate) }

async function page(handler) {
	const root = new Element('div')
	const requests = []
	const context = {
		document: { getElementById: (id) => id === 'mcp-item-protections' ? root : null, createElement: (tag) => new Element(tag) },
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
	vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../src/admin/protection/item-protections.js'), 'utf8'), context)
	await tick()
	return { root, requests }
}
const listed = { revision: '4', entries: [
	{ id: 'e1', type: 'deck.card.personal', rules: 1, createdAt: 1764547200 },
	{ id: 'e2', type: 'occurrence.admin.uid', rules: 2, createdAt: 1764547200 },
], totalRules: 3, page: 1, pageSize: 50, hasMore: false }

test('entries are opaque: a personal mark is "Personal mark", with kind, rule count and creation only', async () => {
	const { root } = await page(() => [200, listed])
	const rows = root.all((node) => node.tag === 'li')
	assert.match(rows[0].textContent, /^Personal mark · Rules: 1 · /)
	assert.match(rows[1].textContent, /^Event occurrence, every copy · Rules: 2 · /)
	assert.match(root.textContent, /Rules in total: 3/)
})

test('a protection reference is added by its identifier with the loaded revision; the owner field only for one owner', async () => {
	const { root, requests } = await page((request) => request.method === 'POST' ? [200, { revision: '5', receiptId: 'r9', changed: true }] : [200, listed])
	const kind = root.byId('mcp-item-protection-kind')
	assert.equal(root.byId('mcp-item-protection-owner').hidden, true)
	kind.value = 'event:common'
	kind.listeners.change()
	assert.equal(root.byId('mcp-item-protection-owner').hidden, false)
	kind.value = 'occurrence'
	kind.listeners.change()
	root.byId('mcp-item-protection-identifier').value = ' ref-abc '
	root.button('Protect')[0].listeners.click()
	await tick()
	const sent = requests.find((request) => request.method === 'POST')
	assert.deepEqual(sent.body, { expectedRevision: '4', kind: 'occurrence', identifier: 'ref-abc' })
	assert.equal(root.button('Undo').length, 1)
})

test('an unreadable list says so, and a used or expired reference gets the same generic answer', async () => {
	const failed = await page(() => [503, { error: 'Unavailable' }])
	assert.match(failed.root.textContent, /The item protections cannot be read right now/)
	const used = await page((request) => request.method === 'POST' ? [404, { error: 'NotFound' }] : [200, listed])
	used.root.byId('mcp-item-protection-kind').value = 'occurrence'
	used.root.byId('mcp-item-protection-identifier').value = 'ref-used'
	used.root.button('Protect')[0].listeners.click()
	await tick()
	assert.match(used.root.textContent, /This protection or reference is not available/)
})

test('administrative type identifier and owner have associated labels', async () => {
	const { root } = await page(() => [200, listed])
	for (const id of ['mcp-item-protection-kind', 'mcp-item-protection-identifier', 'mcp-item-protection-owner']) {
		assert.equal(root.all((n) => n.tag === 'label' && n.htmlFor === id && n.textContent !== '').length, 1, id)
	}
})
