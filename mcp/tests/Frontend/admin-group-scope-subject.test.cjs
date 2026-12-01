/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
const { test } = require('node:test')
const assert = require('node:assert/strict')
const vm = require('./AdminContext.cjs')
const fs = require('node:fs')
const path = require('node:path')

/** Compose the new subject adapter against observable existing drawer boundaries. */
function fixture(confirm = true) {
	const calls = [], saves = [], confirmations = []
	const context = { seq: 0, uid: null, modules: {}, form: {}, userInput: {},
		api: async (...args) => { calls.push(args); return { current: { count: null }, proposed: { mode: 'restricted', count: 1 } } },
		scopePath: (module, suffix = '') => '/api/scope/' + context.uid + '/' + module + suffix,
		openUser: async (uid) => { context.uid = uid; context.seq++ },
		loadSubject: async (uid) => { context.uid = uid; context.seq++ },
		mayReplace: () => true, openDrawer: () => {}, current: (state) => state.seq === context.seq,
		emptyText: () => 'User scope empty', saveModule: async (state) => saves.push(state), rerender: () => {}, note: () => {}, saveFailed: () => {},
	}
	const window = { OCA: { Mcp: { Admin: { modules: { scope: {} }, scope: {} } } },
		confirm: (text) => { confirmations.push(text); return confirm } }
	vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../src/admin/scope/subjects.js'), 'utf8'),
		{ window, t: (_, text, params = {}) => text.replace(/\{(\w+)\}/g, (_, key) => params[key]), Event: class {} })
	window.OCA.Mcp.Admin.modules.scope.subjects(context)
	return { context, calls, saves, confirmations, public: window.OCA.Mcp.Admin.scope }
}

test('group and member stay separate and the member is only transient request context', async () => {
	const f = fixture()
	await f.public.openGroup('team/a', 'alice', 'files')
	assert.equal(f.context.scopePath('files'), '/api/group-scope/files')
	await f.context.api('GET', f.context.scopePath('files'), { page: '2' })
	assert.deepEqual(JSON.parse(JSON.stringify(f.calls[0])), ['GET', '/api/group-scope/files', { page: '2', groupId: 'team/a', memberUid: 'alice' }, null])
	await f.context.api('PUT', f.context.scopePath('files'), null, { items: ['42'] })
	assert.equal(f.calls[1][3].memberUid, 'alice')
	assert.equal(f.calls[1][3].groupId, 'team/a')
	assert.equal(f.context.uid, 'alice')
	await f.context.openUser('bob')
	assert.equal(f.context.groupId, null)
	assert.equal(f.context.scopePath('files'), '/api/scope/bob/files')
	assert.equal(f.context.form.hidden, false)
})

test('group confirmation uses the server preview and never saves after cancellation', async () => {
	const f = fixture(false)
	await f.public.openGroup('team', 'alice', 'files')
	const state = { module: 'files', seq: f.context.seq, revision: '7', mode: 'restricted', items: [{ id: '42' }] }
	await f.context.saveModule(state)
	assert.equal(f.calls[0][0], 'POST')
	assert.equal(f.calls[0][1], '/api/group-scope/files/preview')
	assert.equal(f.calls[0][3].expectedRevision, '7')
	assert.match(f.confirmations[0], /team/)
	assert.match(f.confirmations[0], /1/)
	assert.equal(f.saves.length, 0)
})

test('an approved preview goes through the existing save and receipt flow', async () => {
	const f = fixture()
	await f.public.openGroup('team', 'alice', 'files')
	const state = { module: 'files', seq: f.context.seq, revision: '7', mode: 'restricted', items: [{ id: '42' }] }
	await f.context.saveModule(state)
	assert.equal(f.saves[0], state)
	assert.equal(state.saving, false)
})

test('a preview that finishes after another subject opens cannot save or ask for confirmation', async () => {
	const f = fixture()
	await f.public.openGroup('team', 'alice', 'files')
	let answer
	f.context.api = () => new Promise((resolve) => { answer = resolve })
	const work = f.context.saveModule({ module: 'files', seq: f.context.seq, revision: '7', mode: 'restricted', items: [] })
	await f.context.openUser('bob')
	answer({ current: { count: 0 }, proposed: { mode: 'restricted', count: 0 } })
	await work
	assert.equal(f.saves.length, 0)
	assert.equal(f.confirmations.length, 0)
})

test('a GID is never silently used as a member UID', async () => {
	const f = fixture()
	assert.equal(await f.public.openGroup('team', '', 'files'), false)
	assert.equal(f.context.uid, null)
	assert.equal(f.calls.length, 0)
})

test('a draft edited while preview is pending must be previewed again before confirmation', async () => {
	const f = fixture()
	await f.public.openGroup('team', 'alice', 'files')
	let answer
	f.context.api = () => new Promise((resolve) => { answer = resolve })
	const state = { module: 'files', seq: f.context.seq, revision: '7', mode: 'restricted', items: [{ id: '42' }] }
	const work = f.context.saveModule(state)
	state.items = [{ id: '43' }]
	answer({ current: { count: 0 }, proposed: { mode: 'restricted', count: 1 } })
	await work
	assert.equal(f.saves.length, 0)
	assert.equal(f.confirmations.length, 0)
})


test('empty group selections describe the restriction on every member rather than only the navigator', async () => {
	const f = fixture()
	await f.public.openGroup('team', 'alice', 'files')
	assert.match(f.context.emptyText('files'), /every member/)
	await f.context.openUser('bob')
	assert.equal(f.context.emptyText('files'), 'User scope empty')
})
