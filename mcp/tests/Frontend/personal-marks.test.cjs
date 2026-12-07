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
			const [status, data] = await handler(request)
			return { ok: status < 400, status, json: async () => data }
		},
	}
	context.window = context
	vm.createContext(context)
	const manifest = fs.readFileSync(path.join(__dirname, '../../src/settings.manifest'), 'utf8').trim().split('\n')
	for (const unit of manifest.filter((name) => name.startsWith('settings/my-marks'))) {
		vm.runInContext(fs.readFileSync(path.join(__dirname, '../../src', unit), 'utf8'), context)
	}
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

/** Native cursors are opaque and must remain attached to the collection/candidate that produced them. */
test('collection and Deck candidate next pages remain reachable', async () => {
	const { root, requests } = await page(server({
		'GET /apps/mcp/api/my/marks/candidates/card': (request) => {
			const url = new URL(request.url, 'http://localhost')
			if (!url.searchParams.has('boardId')) return [200, { items: [{ boardId: url.searchParams.has('cursor') ? '4' : '3', title: 'Board' }], nextCursor: url.searchParams.has('cursor') ? null : 'collections-2' }]
			return [200, { items: [{ cardId: url.searchParams.has('cursor') ? '20' : '10', title: 'Native card', markedByYou: false, protectedByAdministrator: false }], nextCursor: url.searchParams.has('cursor') ? null : 'cards-2' }]
		},
	}))
	root.all((n) => n.className === 'mcp-my-marks-collections-pager')[0].button('Next')[0].listeners.click()
	await tick()
	assert.ok(requests.some((r) => r.url.includes('cursor=collections-2')))
	root.button('Search')[0].listeners.click()
	await tick()
	root.all((n) => n.className === 'mcp-my-marks-candidates-pager')[0].button('Next')[0].listeners.click()
	await tick()
	assert.ok(requests.some((r) => r.url.includes('boardId=4') && r.url.includes('cursor=cards-2')))
	root.all((n) => n.id === 'mcp-my-marks-query')[0].value = 'new filter'
	root.button('Search')[0].listeners.click()
	await tick()
	const last = requests.filter((r) => r.url.includes('boardId=4')).at(-1)
	assert.equal(new URL(last.url, 'http://localhost').searchParams.has('cursor'), false)
})

test('reference pagination and a mark mutation share the refreshed revision', async () => {
	let revision = '7'
	let live = true
	const { root, requests } = await page(server({
		'GET /apps/mcp/api/my/marks/references': (request) => [200, { revision, items: live ? [{ reference: 'ref1', expiresAt: 2000000000 }] : [], hasMore: new URL(request.url, 'http://localhost').searchParams.get('page') !== '2' }],
		'GET /apps/mcp/api/my/marks?': () => [200, { ...marks, revision }],
		'DELETE /apps/mcp/api/my/marks/m1': () => { revision = '8'; return [200, { revision, receiptId: 'r1', changed: true }] },
		'DELETE /apps/mcp/api/my/marks/references/ref1': (request) => {
			assert.equal(request.body.expectedRevision, '8')
			live = false; revision = '9'; return [200, { revision, changed: true }]
		},
	}))
	root.all((n) => n.className === 'mcp-my-references-pager')[0].button('Next')[0].listeners.click()
	await tick()
	assert.ok(requests.some((r) => r.url.includes('/references?page=2')))
	root.button('Show to my MCP clients again')[0].listeners.click()
	await tick()
	root.button('Revoke')[0].listeners.click()
	await tick()
	assert.ok(requests.filter((r) => r.url.includes('/api/my/marks?')).length >= 3)
	assert.ok(requests.filter((r) => r.url.includes('/references?page=')).length >= 4)
})

test('reference conflict stays visible after both snapshots reload without retrying the write', async () => {
	const { root, requests } = await page(server({
		'GET /apps/mcp/api/my/marks/references': [200, { revision: '7', items: [{ reference: 'ref1', expiresAt: 2000000000 }], hasMore: false }],
		'DELETE /apps/mcp/api/my/marks/references/ref1': [409, { error: 'Conflict' }],
	}))
	root.button('Revoke')[0].listeners.click()
	await tick()
	assert.match(root.textContent, /Your marks changed in the meantime/)
	assert.equal(requests.filter((r) => r.method === 'DELETE').length, 1)
})

test('all personal picker controls have translated associated labels', async () => {
	const { root } = await page(server())
	for (const id of ['mcp-my-marks-kind', 'mcp-my-marks-collection', 'mcp-my-marks-query', 'mcp-my-marks-from', 'mcp-my-marks-to']) {
		const labels = root.all((n) => n.tag === 'label' && n.htmlFor === id && n.textContent !== '')
		assert.equal(labels.length, 1, id)
	}
})

test('Calendar event and occurrence actions keep the page that produced the native selection', async () => {
	const { root, requests } = await page(server({
		'GET /apps/mcp/api/my/marks/candidates/event': (request) => {
			const url = new URL(request.url, 'http://localhost')
			if (!url.searchParams.has('calendarUri')) return [200, { items: [{ calendarUri: 'native', name: 'Calendar' }], nextCursor: null }]
			return [200, { items: [{ uid: 'series', objectUri: 'series.ics', title: 'Series', start: '2030-01-01', recurring: true, markedByYou: false, protectedByAdministrator: false }], hasMore: url.searchParams.get('page') === '1' }]
		},
		'GET /apps/mcp/api/my/marks/candidates/occurrence': (request) => [200, { items: [{ rid: 'instant:20300102T100000Z', title: 'Occurrence', start: '2030-01-02', end: '2030-01-02', allDay: false, markedByYou: false, protectedByAdministrator: false }], hasMore: new URL(request.url, 'http://localhost').searchParams.get('page') === '1' }],
		'POST /apps/mcp/api/my/marks': [200, { revision: '7', receiptId: 'r1', changed: true }],
	}))
	const field = (id) => root.all((n) => n.id === id)[0]
	field('mcp-my-marks-kind').value = 'event'
	field('mcp-my-marks-kind').listeners.change()
	await tick()
	field('mcp-my-marks-from').value = '2030-01-01'
	field('mcp-my-marks-to').value = '2030-01-05'
	root.button('Search')[0].listeners.click()
	await tick()
	root.all((n) => n.className === 'mcp-my-marks-candidates-pager')[0].button('Next')[0].listeners.click()
	await tick()
	root.button('Hide from my MCP clients')[0].listeners.click()
	await tick()
	assert.equal(requests.find((r) => r.method === 'POST').body.page, 2)
	root.button('Show occurrences')[0].listeners.click()
	await tick()
	root.all((n) => n.className === 'mcp-my-marks-occurrence-pager')[0].button('Next')[0].listeners.click()
	await tick()
	const occurrence = root.all((n) => n.tag === 'li' && n.textContent.startsWith('Occurrence ·'))[0]
	occurrence.button('Hide from my MCP clients')[0].listeners.click()
	await tick()
	const sent = requests.filter((r) => r.method === 'POST').at(-1).body
	assert.equal(sent.page, 2)
	assert.equal(sent.objectUri, 'series.ics')
	assert.equal(sent.rid, 'instant:20300102T100000Z')
})


function deferredReply() {
	let resolve
	const promise = new Promise((answer) => { resolve = answer })
	return { promise, resolve }
}
const inClass = (root, className) => root.all((node) => node.className === className)[0]

test('each displayed list keeps its own CAS revision when the other list changes page', async () => {
	for (const changed of ['marks', 'references']) {
		let current = '7'
		const { root, requests } = await page(server({
			'GET /apps/mcp/api/my/marks/references': (request) => {
				if (changed === 'references' && new URL(request.url, 'http://localhost').searchParams.get('page') === '2') current = '8'
				return [200, { revision: current, items: [{ reference: 'ref1', expiresAt: 2000000000 }], hasMore: true }]
			},
			'GET /apps/mcp/api/my/marks?': (request) => {
				if (changed === 'marks' && new URL(request.url, 'http://localhost').searchParams.get('page') === '2') current = '8'
				return [200, { ...marks, revision: current, hasMore: true }]
			},
			'DELETE /apps/mcp/api/my/marks': [409, { error: 'Conflict' }],
		}))
		const pager = changed === 'marks' ? 'mcp-pager' : 'mcp-my-references-pager'
		inClass(root, pager).button('Next')[0].listeners.click()
		await tick()
		root.button(changed === 'marks' ? 'Revoke' : 'Show to my MCP clients again')[0].listeners.click()
		await tick()
		const sent = requests.find((request) => request.method === 'DELETE')
		assert.ok(sent, 'the old visible action remains operable and lets CAS refuse it')
		assert.equal(sent.body.expectedRevision, '7', 'use the revision of the screen that actually offered the action')
		assert.equal(requests.filter((request) => request.method === 'DELETE').length, 1, 'never retry a stale mutation')
	}
})

test('different valid initial list revisions do not leave visible actions silently inert', async () => {
	const { root, requests } = await page(server({
		'GET /apps/mcp/api/my/marks/references': [200, { revision: '8', items: [{ reference: 'ref1', expiresAt: 2000000000 }], hasMore: false }],
		'DELETE /apps/mcp/api/my/marks': [409, { error: 'Conflict' }],
	}))
	root.button('Show to my MCP clients again')[0].listeners.click()
	await tick()
	assert.equal(requests.find((request) => request.method === 'DELETE')?.body.expectedRevision, '7')
})

test('double Next cannot request a page before its opaque Deck cursor exists', async () => {
	const pending = deferredReply()
	const { root, requests } = await page(server({
		'GET /apps/mcp/api/my/marks/candidates/card': (request) => {
			const url = new URL(request.url, 'http://localhost')
			if (!url.searchParams.has('boardId')) return [200, { items: [{ boardId: '3', title: 'Board' }], nextCursor: null }]
			if (url.searchParams.get('cursor') === 'cursor-2') return pending.promise
			return [200, { items: [{ cardId: '10', title: 'First', markedByYou: false, protectedByAdministrator: false }], nextCursor: 'cursor-2' }]
		},
	}))
	root.button('Search')[0].listeners.click()
	await tick()
	const next = inClass(root, 'mcp-my-marks-candidates-pager').button('Next')[0]
	next.listeners.click()
	next.listeners.click()
	await tick()
	const pages = requests.filter((request) => request.url.includes('boardId='))
	assert.equal(pages.length, 2, 'initial page plus one pending Next, without a guessed cursor')
	assert.equal(new URL(pages[1].url, 'http://localhost').searchParams.get('cursor'), 'cursor-2')
	pending.resolve([200, { items: [{ cardId: '20', title: 'Second', markedByYou: false, protectedByAdministrator: false }], nextCursor: null }])
	await tick()
	assert.match(root.textContent, /Second/)
})

test('a late candidate refusal cannot erase a newer successful filter result', async () => {
	const old = deferredReply()
	const { root } = await page(server({
		'GET /apps/mcp/api/my/marks/candidates/card': (request) => {
			const url = new URL(request.url, 'http://localhost')
			if (!url.searchParams.has('boardId')) return [200, { items: [{ boardId: '3', title: 'Board' }], nextCursor: null }]
			if (url.searchParams.get('q') === 'old') return old.promise
			return [200, { items: [{ cardId: '20', title: 'New result', markedByYou: false, protectedByAdministrator: false }], nextCursor: null }]
		},
	}))
	const query = root.all((node) => node.id === 'mcp-my-marks-query')[0]
	query.value = 'old'; root.button('Search')[0].listeners.click(); await tick()
	query.value = 'new'; root.button('Search')[0].listeners.click(); await tick()
	old.resolve([503, { error: 'Unavailable' }]); await tick()
	assert.match(inClass(root, 'mcp-my-marks-candidates').textContent, /New result/)
	assert.doesNotMatch(root.textContent, /Your marks cannot be read or changed right now/)
})

test('a late collection refusal cannot overwrite the newer collection kind', async () => {
	const old = deferredReply()
	const { root } = await page(server({
		'GET /apps/mcp/api/my/marks/candidates/card': () => old.promise,
		'GET /apps/mcp/api/my/marks/candidates/event': [200, { items: [{ calendarUri: 'native', name: 'Current calendar' }], nextCursor: null }],
	}))
	const kind = root.all((node) => node.id === 'mcp-my-marks-kind')[0]
	kind.value = 'event'; kind.listeners.change(); await tick()
	old.resolve([503, { error: 'Unavailable' }]); await tick()
	assert.match(root.textContent, /Current calendar/)
	assert.doesNotMatch(root.textContent, /Your marks cannot be read or changed right now/)
})

test('a delayed old marks page cannot replace the post-mutation snapshot', async () => {
	const oldPage = deferredReply()
	let asked = false
	let revision = '7'
	let live = true
	const currentMarks = () => ({ ...marks, revision, hasMore: true, items: [{ ...marks.items[0], title: revision === '9' ? 'Current snapshot' : 'Initial snapshot' }] })
	const { root } = await page(server({
		'GET /apps/mcp/api/my/marks?': (request) => {
			if (new URL(request.url, 'http://localhost').searchParams.get('page') === '2' && !asked) { asked = true; return oldPage.promise }
			return [200, currentMarks()]
		},
		'GET /apps/mcp/api/my/marks/references': () => [200, { revision, items: live ? [{ reference: 'ref1', expiresAt: 2000000000 }] : [], hasMore: false }],
		'DELETE /apps/mcp/api/my/marks/references/ref1': () => { live = false; revision = '9'; return [200, { revision, changed: true }] },
	}))
	inClass(root, 'mcp-pager').button('Next')[0].listeners.click()
	await tick()
	root.button('Revoke')[0].listeners.click()
	await tick()
	assert.match(root.textContent, /Current snapshot/)
	oldPage.resolve([200, { ...marks, revision: '7', hasMore: true, items: [{ ...marks.items[0], title: 'Obsolete snapshot' }] }])
	await tick()
	assert.match(root.textContent, /Current snapshot/)
	assert.doesNotMatch(root.textContent, /Obsolete snapshot/)
})
