/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'
const { test } = require('node:test')
const assert = require('node:assert/strict')
const vm = require('node:vm')
const manifest = require('./AdminManifest.cjs')

/** Minimal DOM for the real picker, including its delegated selection events. */
class Element {
	constructor(tag) {
		Object.assign(this, { tag, children: [], attributes: {}, dataset: {}, listeners: {}, value: '', hidden: false, style: {}, _text: '' })
		this.classes = new Set()
	}
	get classList() {
		return {
			add: (name) => this.classes.add(name),
			toggle: (name, on) => on ? this.classes.add(name) : this.classes.delete(name),
			remove: (name) => this.classes.delete(name),
			contains: (name) => this.classes.has(name),
		}
	}
	set className(value) { this.classes = new Set(value.split(/\s+/)) }
	get className() { return [...this.classes].join(' ') }
	setAttribute(name, value) { this.attributes[name] = String(value); if (name === 'id') this.id = value }
	removeAttribute(name) { delete this.attributes[name] }
	append(...children) { this.children.push(...children) }
	replaceChildren(...children) { this.children = children; this._text = '' }
	set textContent(value) { this._text = String(value); this.children = [] }
	get textContent() { return this._text + this.children.map(child => typeof child === 'string' ? child : child.textContent).join('') }
	addEventListener(name, action) { this.listeners[name] = action }
	contains(target) { return this === target || this.children.some(child => typeof child !== 'string' && child.contains(target)) }
	matches(selector) {
		if (selector.startsWith('.')) return this.classes.has(selector.slice(1))
		const role = selector.match(/^\[role="([^"]+)"\]$/)
		return role ? this.attributes.role === role[1] : this.tag === selector
	}
	closest(selector) { return this.matches(selector) ? this : null }
	querySelectorAll(selector) {
		return this.children.flatMap(child => typeof child === 'string' ? [] : [...(child.matches(selector) ? [child] : []), ...child.querySelectorAll(selector)])
	}
	focus() {}
}

/** Load production registrations in a realm with no global DOM helper. */
function page(serve = async () => ({})) {
	const ids = {}
	const document = {
		createElement: tag => new Element(tag),
		getElementById: id => ids[id] ||= new Element('div'),
		addEventListener() {},
		body: new Element('body'),
	}
	const calls = []
	const errors = []
	const root = { document, t: (_, text) => text, setTimeout: () => {}, confirm: () => true,
		console: { error: (...args) => errors.push(args) } }
	root.window = root
	vm.createContext(root)
	const files = ['admin/registration.js', ...manifest.fragments().filter(file => file.startsWith('admin/picker/')),
		'admin/protection/exclusion-tags.js', 'admin/logs/readers.js']
	for (const file of files) vm.runInContext(manifest.fragment(file), root, { filename: file })
	assert.equal(Object.hasOwn(root, 'el'), false)
	const context = {
		el: (tag, attrs) => Object.assign(new Element(tag), attrs),
		api: async (method, path, body) => {
			calls.push({ method, path, body: body && JSON.parse(JSON.stringify(body)) })
			return serve(method, path, body)
		},
		notifyError: message => assert.fail(message), followRevision() {}, oneStep: () => true, announce() {}, load() {},
	}
	const admin = root.OCA.Mcp.Admin
	admin.modules.protection.exclusionTags(context)
	admin.modules.logs.readers(context)
	return { admin, context, document, ids, calls, errors }
}

/** Finish the asynchronous save started by the picker's delegated DOM event. */
async function select(container, id) {
	const list = container.querySelectorAll('[role="listbox"]')[0]
	const target = list.querySelectorAll('[role="option"]').find(option => option.dataset.optionId === id)
	assert.ok(target, 'the requested option is rendered')
	list.listeners.mousedown({ target, preventDefault() {} })
	await new Promise(setImmediate)
}

for (const selectedIds of [[], ['1']]) {
	test(`real picker mounts options and selected chips (${JSON.stringify(selectedIds)}) without a global el`, () => {
		const { admin, document } = page()
		const container = document.createElement('div')
		const picker = admin.picker.create({ container, options: [{ id: '1', label: 'Sensitive' }], selectedIds,
			searchLabel: 'Search', listLabel: 'Tags', emptyOptionsText: 'Empty', noMatchText: 'No match', save: async () => {} })
		assert.equal(container.querySelectorAll('[role="listbox"]').length, 1)
		assert.equal(container.querySelectorAll('[role="option"]').length, 1)
		assert.equal(container.querySelectorAll('.mcp-picker-chip').length, selectedIds.length)
		assert.deepEqual(Array.from(picker.getSelected()), selectedIds)
	})
}

test('exclusion tags: successful GET mounts the picker and selection persists through PUT', async () => {
	const { context, ids, calls } = page(async () => ({ tags: [{ id: '1', name: 'Sensitive', type: 'collaborative' }], selected: [] }))
	await context.initTagsSection()
	const container = ids['mcp-tags-list']
	assert.doesNotMatch(container.textContent, /Could not load system tags/)
	assert.equal(container.querySelectorAll('[role="listbox"]').length, 1)
	await select(container, '1')
	assert.deepEqual(calls, [{ method: 'GET', path: '/api/admin/tags', body: undefined },
		{ method: 'PUT', path: '/api/admin/tags', body: { tagIds: ['1'] } }])
	assert.equal(container.querySelectorAll('.mcp-picker-chip').length, 1)
})

test('exclusion tags: an empty catalog retains the ordinary empty fallback', async () => {
	const { context, ids, calls } = page(async () => ({ tags: [], selected: [] }))
	await context.initTagsSection()
	assert.match(ids['mcp-tags-list'].textContent, /No system tags found/)
	assert.doesNotMatch(ids['mcp-tags-list'].textContent, /Could not load system tags/)
	assert.equal(calls.length, 1)
})

test('log readers: groups mount and selecting one saves the confirmed previous state', async () => {
	const data = { allGroups: [{ id: '1', displayName: 'Readers' }], groups: [], missing: [], version: 0, revision: '10' }
	const { context, ids, calls } = page(async (method, path, body) => method === 'GET' ? data
		: { ...data, groups: body.groups, version: 1, revision: '11' })
	await context.initLogsAccess()
	const container = ids['mcp-logs-groups']
	assert.doesNotMatch(container.textContent, /Could not load the groups/)
	assert.equal(container.querySelectorAll('[role="listbox"]').length, 1)
	await select(container, '1')
	assert.deepEqual(calls[1], { method: 'PUT', path: '/api/logs-access', body: {
		groups: ['1'], previous: [], version: 0, expectedRevision: '10',
	} })
	assert.equal(container.querySelectorAll('.mcp-picker-chip').length, 1)
})

for (const [init, containerId, message] of [
	['initTagsSection', 'mcp-tags-list', 'Could not load system tags.'],
	['initLogsAccess', 'mcp-logs-groups', 'Could not load the groups.'],
]) {
	test(`${init}: load failure keeps the UI message and logs the original error`, async () => {
		const cause = new Error('service unavailable')
		const { context, ids, errors } = page(async () => { throw cause })
		await context[init]()
		assert.equal(ids[containerId].textContent, message)
		assert.ok(errors.some(args => args.includes(cause)), 'the actual error reaches console.error')
	})
}
