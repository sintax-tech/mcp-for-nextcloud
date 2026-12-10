/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * Behavioral tests of src/admin/review/notices.js: a review notice is dismissed through its own endpoint and leaves
 * the page only when the server confirms; a failure keeps it, says so, and lets the administrator try again.
 */
const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')

const source = fs.readFileSync(path.join(__dirname, '../../src/admin/review/notices.js'), 'utf8')

/** @param {string} id notice id @returns {Object} a notice element with its dismiss button and status line */
function notice(id) {
	const button = { disabled: false, listeners: {}, addEventListener(type, fn) { this.listeners[type] = fn } }
	const status = { textContent: '' }
	return {
		dataset: { noticeId: id }, removed: false, button, status,
		querySelector: (selector) => selector === '.mcp-review-dismiss' ? button : status,
		remove() { this.removed = true },
	}
}

/** @param {Function} api fake request @param {Object[]} notices page notices @returns {void} */
function mount(api, notices, pending = null, reload = () => {}) {
	const admin = { modules: {}, sessions: {} }
	vm.runInNewContext(source, { window: { OCA: { Mcp: { Admin: admin } }, location: { reload } }, t: (app, text) => text, encodeURIComponent })
	admin.modules.review.notices({ root: { querySelectorAll: () => notices, querySelector: () => pending }, api })
}

test('dismissing posts to the notice endpoint and removes the notice', async () => {
	const calls = []
	const item = notice('grant_fold')
	mount(async (method, url) => { calls.push([method, url]); return { dismissed: true } }, [item])
	await item.button.listeners.click()
	assert.deepEqual(calls, [['POST', '/api/review-notices/grant_fold/dismiss']])
	assert.equal(item.removed, true)
})

test('a failed dismissal keeps the notice and lets the administrator retry', async () => {
	const item = notice('grant_fold')
	mount(async () => { throw new Error('503') }, [item])
	await item.button.listeners.click()
	assert.equal(item.removed, false)
	assert.equal(item.button.disabled, false)
	assert.match(item.status.textContent, /Could not dismiss/)
})

test('retry posts to the permission migration endpoint and refreshes the admin page', async () => {
	const calls = []
	const pending = notice('pending')
	pending.querySelector = (selector) => selector === '.mcp-grant-fold-retry' ? pending.button : pending.status
	mount(async (method, url) => { calls.push([method, url]) }, [], pending, () => calls.push('reload'))
	await pending.button.listeners.click()
	assert.deepEqual(calls, [['POST', '/api/grant-fold/retry'], 'reload'])
})

test('a failed retry leaves the notice and restores the button', async () => {
	const pending = notice('pending')
	pending.querySelector = (selector) => selector === '.mcp-grant-fold-retry' ? pending.button : pending.status
	mount(async () => { throw new Error('503') }, [], pending, () => assert.fail('page reloaded on failure'))
	await pending.button.listeners.click()
	assert.equal(pending.button.disabled, false)
	assert.match(pending.status.textContent, /permission migration could not finish/)
})
