/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')

async function show(problems, enabled = true) {
	const elements = new Map(['enabled', 'hosts', 'limit', 'save', 'status', 'info'].map(id => [
		'mcp-chat-attachments-' + id, { addEventListener() {} },
	]))
	const admin = { modules: {} }
	vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../src/admin/checkout/chat-attachments.js'), 'utf8'), {
		OCA: { Mcp: { Admin: admin } },
		document: { getElementById: id => elements.get(id) },
		t: (_app, message) => message,
	})
	const context = { api: async () => ({ enabled, problems, mib: 20, maxMib: 512 }) }
	admin.modules.checkout.chatAttachments(context)
	await context.initChatAttachments()
	return elements.get('mcp-chat-attachments-info').textContent
}

test('disabled native file locking is a diagnostic while attachment imports remain available', async () => {
	const diagnostic = /Protection against concurrent file creation is reduced/
	assert.doesNotMatch(await show([]), diagnostic)
	const warning = await show(['file-locking-disabled'])
	assert.match(warning, diagnostic)
	assert.doesNotMatch(warning, /Unavailable on this server/)
	assert.match(warning, /120 to 540 seconds/)
	assert.match(await show(['file-locking-disabled'], false), /Off: the attachment tools are hidden/)
	const blocked = await show(['proxy', 'file-locking-disabled'])
	assert.match(blocked, /Unavailable on this server now: A proxy/)
	assert.match(blocked, diagnostic)
})
