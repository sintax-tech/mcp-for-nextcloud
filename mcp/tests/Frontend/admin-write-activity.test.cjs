/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
const { test } = require('node:test')
const assert = require('node:assert/strict')
const vm = require('node:vm')
const AdminManifest = require('./AdminManifest.cjs')

function open(answer, name = 'write-activity') {
	const box = { checked: false, disabled: false, addEventListener(name, listener) { this[name] = listener } }
	const status = { textContent: '' }
	const calls = []
	const admin = { modules: {} }
	vm.runInNewContext(AdminManifest.fragment('admin/activity/writes.js'), {
		OCA: { Mcp: { Admin: admin } },
		document: { getElementById: id => ({ ['mcp-' + name]: box, ['mcp-' + name + '-status']: status })[id] },
		t: (_app, message) => message,
	})
	admin.modules.attachWriteRecords({
		api: async (method, url, body) => {
			calls.push([method, url, JSON.stringify(body)])
			return answer()
		},
		flash() {},
	})
	return { box, status, calls }
}

test('the switch of MCP writes in Activity is saved on its own route', async () => {
	const page = open(() => ({ enabled: true }))
	page.box.checked = true
	await page.box.change()
	assert.deepEqual(page.calls, [['PUT', '/api/write-activity', '{"enabled":true}']])
	assert.deepEqual([page.box.checked, page.box.disabled, page.status.textContent], [true, false, 'Saved'])
})

test('a refused save puts the switch back', async () => {
	const page = open(() => { throw new Error('refused') })
	page.box.checked = true
	await page.box.change()
	assert.deepEqual([page.box.checked, page.box.disabled, page.status.textContent], [false, false, 'Not saved'])
})

test('the switch of the audit log is saved on its own route', async () => {
	const page = open(() => ({ enabled: true }), 'write-audit')
	page.box.checked = true
	await page.box.change()
	assert.deepEqual(page.calls, [['PUT', '/api/write-audit', '{"enabled":true}']])
	assert.deepEqual([page.box.checked, page.status.textContent], [true, 'Saved'])
})
