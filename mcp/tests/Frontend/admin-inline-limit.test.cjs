/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
const { test } = require('node:test')
const assert = require('node:assert/strict')
const vm = require('node:vm')
const AdminManifest = require('./AdminManifest.cjs')

const STATE = { configuredBytes: 52428800, effectiveBytes: 8388608, phpBytes: 8388608, inlineConfiguredBytes: 524288, inlineEffectiveBytes: 524288, inlineMaxBytes: 16777216 }

async function open(fails = false) {
	const elements = new Map()
	for (const prefix of ['mcp-checkout-limit', 'mcp-inline-limit']) {
		for (const suffix of ['', '-save', '-status', '-info']) {
			elements.set(prefix + suffix, { disabled: false, addEventListener(name, listener) { this[name] = listener } })
		}
	}
	const calls = []
	const errors = []
	const admin = { modules: {} }
	vm.runInNewContext(AdminManifest.fragment('admin/checkout/upload-limit.js'), {
		OCA: { Mcp: { Admin: admin } },
		document: { getElementById: id => elements.get(id) },
		t: (_app, message, values = {}) => message.replace(/\{(\w+)\}/g, (_match, key) => values[key]),
	})
	const context = {
		api: async (method, _url, body) => {
			calls.push([method, JSON.stringify(body)])
			if (fails && method === 'PUT') throw new Error('refused')
			return STATE
		},
		flash() {},
		notifyError: message => errors.push(message),
	}
	admin.modules.checkout.uploadLimit(context)
	await context.initCheckoutLimit()
	return { calls, errors, get: id => elements.get(id) }
}

test('the inline limit is shown in KiB and saved alone', async () => {
	const page = await open()
	assert.equal(page.get('mcp-inline-limit').value, '512')
	assert.match(page.get('mcp-inline-limit-info').textContent, /Effective limit: 512 KiB/)
	page.get('mcp-inline-limit').value = '1024'
	await page.get('mcp-inline-limit-save').click()
	assert.deepEqual(page.calls.at(-1), ['PUT', '{"inlineKib":1024}'])
	assert.equal(page.get('mcp-inline-limit-status').textContent, 'Saved')
	page.get('mcp-checkout-limit').value = '60'
	await page.get('mcp-checkout-limit-save').click()
	assert.deepEqual(page.calls.at(-1), ['PUT', '{"mib":60}'])
})

test('a value outside 1 to 16384 KiB is refused without a request', async () => {
	const page = await open()
	for (const value of ['0', '16385', '1.5', 'x']) {
		page.get('mcp-inline-limit').value = value
		await page.get('mcp-inline-limit-save').click()
		assert.match(page.get('mcp-inline-limit-status').textContent, /from 1 to 16384/)
	}
	assert.equal(page.calls.length, 1)
})

test('a refused save reports the inline limit and enables the button again', async () => {
	const page = await open(true)
	page.get('mcp-inline-limit').value = '700'
	await page.get('mcp-inline-limit-save').click()
	assert.deepEqual(page.errors, ['Could not save the file size limit inside a call.'])
	assert.equal(page.get('mcp-inline-limit-save').disabled, false)
})
