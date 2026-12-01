/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
const { test } = require('node:test')
const assert = require('node:assert/strict')
const vm = require('./AdminContext.cjs')
const fs = require('node:fs')
const path = require('node:path')
const tick = async () => { for (let i = 0; i < 8; i++) await new Promise(setImmediate) }

/** A minimal existing group view with no selected/live group and an observed policy API. */
async function fixture(handler) {
	const calls = [], nodes = []
	const el = (tag, props = {}, children = []) => ({ tag, ...props, children, append(...v) { this.children.push(...v) },
		replaceChildren(...v) { this.children = v }, setAttribute() {}, addEventListener() {} })
	const context = { root: { after(node) { nodes.push(node) } }, el, moduleName: (name) => name, say() {},
		api: async (...args) => { calls.push(args); return handler(...args) } }
	const window = { OCA: { Mcp: { Admin: { modules: {} } } }, confirm: () => true, dispatchEvent() {}, addEventListener() {} }
	vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../src/admin/group-scope/orphans.js'), 'utf8'),
		{ window, URLSearchParams, setTimeout: () => 1, CustomEvent: class {}, t: (_, text, values = {}) => text.replace(/\{(\w+)\}/g, (_, key) => values[key]) })
	window.OCA.Mcp.Admin.modules.groupScope.orphans(context)
	await tick()
	const all = (node) => [node, ...(node.children || []).flatMap((n) => typeof n === 'object' ? all(n) : [])]
	return { calls, nodes, all: () => nodes.flatMap(all) }
}

test('orphan rules are visible without any live group or member and reveal only their opaque summary', async () => {
	const f = await fixture(() => ({ items: [{ groupId: 'deleted/opaque', module: 'files', count: 2, secretTitle: 'SECRET' }], revision: '7', page: 1, hasMore: false }))
	assert.match(JSON.stringify(f.nodes), /deleted\/opaque/)
	assert.doesNotMatch(JSON.stringify(f.nodes), /SECRET|memberUid/)
	assert.equal(f.all().some((n) => n.tag === 'input'), false)
})

test('removal uses GID and family only and undo uses the existing receipt endpoint', async () => {
	const f = await fixture((method) => method === 'GET'
		? { items: [{ groupId: 'deleted', module: 'files', count: 0 }], revision: '7', page: 1, hasMore: false }
		: { revision: '8', changed: true, receiptId: 'receipt' })
	await f.all().find((n) => n.textContent === 'Remove restriction').onclick()
	const removed = f.calls.find((c) => c[0] === 'DELETE')
	assert.deepEqual(JSON.parse(JSON.stringify(removed[2])), { groupId: 'deleted', module: 'files', expectedRevision: '7' })
	await f.all().find((n) => n.textContent === 'Undo').onclick()
	assert.ok(f.calls.some((c) => c[0] === 'POST' && c[1] === '/api/grants/undo' && c[2].receiptId === 'receipt'))
})

test('a failed read stays unavailable with an explicit retry, without displaying an empty saved policy', async () => {
	const f = await fixture(() => { throw new Error('Unavailable') })
	assert.ok(f.all().some((n) => n.textContent === 'Retry reading missing-group restrictions'))
	assert.equal(f.nodes[0].hidden, false)
	assert.equal(f.all().some((n) => n.textContent === 'Remove restriction'), false)
})


test('an empty first page without more rules is hidden when no undo or failure needs attention', async () => {
	const f = await fixture(() => ({ items: [], revision: '7', page: 1, hasMore: false }))
	assert.equal(f.nodes[0].hidden, true)
})

test('an empty filtered page with more saved rules remains visible for pagination', async () => {
	const f = await fixture(() => ({ items: [], revision: '7', page: 1, hasMore: true }))
	assert.equal(f.nodes[0].hidden, false)
})

test('the initial read stays hidden until a failure needs attention', async () => {
	let rejectRead
	const f = await fixture(() => new Promise((resolve, reject) => { rejectRead = reject }))
	assert.equal(f.nodes[0].hidden, true)
	rejectRead(new Error('Unavailable'))
	await tick()
	assert.equal(f.nodes[0].hidden, false)
	assert.ok(f.all().some((n) => n.textContent === 'Retry reading missing-group restrictions'))
})
