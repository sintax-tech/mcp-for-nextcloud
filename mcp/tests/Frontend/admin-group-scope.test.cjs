/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Optional behavioral coverage on the existing frontend runner; PHPUnit remains the required CI gate. */
const { test } = require('node:test')
const assert = require('node:assert/strict')
const vm = require('./AdminContext.cjs')
const fs = require('node:fs')
const path = require('node:path')

/** Load only the detached presenter; loading it must have no request, listener or startup effect. */
function fixture() {
	const calls = []
	const context = { window: {}, fetch: () => { throw new Error('Unexpected request') },
		document: { getElementById: () => { throw new Error('Unexpected startup') } } }
	vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../src/admin/group-scope/rows.js'), 'utf8'), context)
	const el = (tag, props = {}, children = []) => ({ tag, ...props, children, attributes: {}, listeners: {},
		setAttribute(key, value) { this.attributes[key] = value },
		addEventListener(key, value) { this.listeners[key] = value },
	})
	const labels = { scope: 'Resource scope', unrestricted: 'All resources', empty: 'Nothing selected',
		selected: (count) => count + ' selected', unavailable: 'Not available', noSharing: 'Choosing does not share resources.' }
	const view = { el, labels, moduleName: (module) => module, busy: false,
		open: (...args) => calls.push(args) }
	return { render: context.window.OCA.Mcp.Admin.groupScopeRows.render, view, calls }
}

/** A summary describes a saved group restriction, not whether its members can reach any resource. */
function row(overrides = {}) {
	return { subjectType: 'group', groupId: 'team', module: 'files', mode: 'unrestricted', count: null, active: false, ...overrides }
}

test('three saved states remain textual and shipping-unavailable controls cannot open an editor', () => {
	const { render, view, calls } = fixture()
	for (const [saved, expected] of [[row(), 'All resources'], [row({ mode: 'restricted', count: 0 }), 'Nothing selected'],
		[row({ mode: 'restricted', count: 2 }), '2 selected']]) {
		const [node] = render('team', [saved], view)
		assert.equal(node.className, 'mcp-group-row')
		assert.equal(node.children[0].className, 'mcp-group-module')
		assert.equal(node.children[1].textContent, expected)
		assert.equal(node.children[1].disabled, true)
		assert.match(node.children[1].attributes['aria-label'], new RegExp(expected))
		node.children[1].listeners.click()
		assert.equal(node.children[2].textContent, 'Not available')
	}
	assert.deepEqual(calls, [])
})

test('an explicitly active adapter keeps the exact GID and blocks duplicate interaction while busy', () => {
	const { render, view, calls } = fixture()
	const [node] = render('team', [row({ active: true })], view)
	assert.equal(node.children[2].textContent, 'Choosing does not share resources.')
	node.children[1].listeners.click()
	assert.deepEqual(calls, [['team', 'files']])
	const [busy] = render('team', [row({ active: true })], { ...view, busy: true })
	busy.children[1].listeners.click()
	assert.equal(calls.length, 1)
})

test('malformed or foreign group data fails before constructing even one visible row', () => {
	const { render, view } = fixture()
	const malformed = [null, row({ groupId: 'TEAM' }), row({ subjectType: 'user' }), row({ active: 'true' }),
		row({ mode: 'restricted', count: null }), row({ mode: 'unrestricted', count: 0 }),
		row({ mode: 'restricted', count: -1 }), row({ mode: 'restricted', count: 1.5 }), row({ module: '<content>' })]
	for (const value of malformed) {
		assert.throws(() => render('team', [row(), value], { ...view, el: () => { assert.fail('Partial rows constructed') } }),
			/Invalid group scope rows/)
	}
	assert.throws(() => render('team', [row(), row()], view), /Invalid group scope rows/)
	assert.throws(() => render('team', [], view), /Invalid group scope rows/)
})

test('presenter never copies item titles, paths, dates or markup from an arbitrary response', () => {
	const { render, view } = fixture()
	const [node] = render('team', [row({ items: [{ title: 'SECRET EVENT', date: '2030-01-01' }], name: '<script>SECRET</script>' })], view)
	const text = JSON.stringify(node)
	assert.doesNotMatch(text, /SECRET|2030|script/)
	assert.equal(node.children[1].type, 'button')
})
