/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Covers Mail level selection, granular tags and admin write warnings. */
const { test } = require('node:test')
const assert = require('node:assert/strict')
const vm = require('./AdminContext.cjs')
const path = require('node:path')

const root = path.join(__dirname, '../..')
const plain = (value) => JSON.parse(JSON.stringify(value))

/**
 * The admin scripts run in one context, in the order the template loads them.
 *
 * @param {string[]} files scripts under src/admin/
 * @return {object} the context, with t() returning its source text
 */
function load(files) {
	const context = { t: (app, text) => text }
	for (const file of files) {
		vm.runInNewContext(require('./AdminManifest.cjs').script(file), context)
	}
	return context
}

/** @return {string[]} GrantCatalog::CATALOG['mail'], read from the PHP source */
function mailOperations() {
	const policy = require('./AdminTemplates.cjs').read(path.join(root, 'lib/Access/Grants/GrantCatalog.php'), 'utf8')
	const line = policy.match(/'mail' => \[([^\]]*)\]/)
	assert.ok(line, 'the Mail entry of GrantCatalog::CATALOG')
	return [...line[1].matchAll(/'([\w.]+)'/g)].map((match) => match[1])
}

test('Mail levels are cumulative and leave tags available as a separate permission', () => {
	const Levels = load(['admin-levels.js']).McpAdminLevels
	const operations = mailOperations()
	assert.deepEqual(operations, ['read', 'read_attachments', 'save_attachments', 'flags', 'move', 'draft', 'send', 'tags'])
	const expected = {
		none: [],
		read: ['read', 'read_attachments', 'save_attachments'],
		modify: ['read', 'read_attachments', 'save_attachments', 'flags', 'move'],
		draft: ['read', 'read_attachments', 'save_attachments', 'flags', 'move', 'draft'],
		send: ['read', 'read_attachments', 'save_attachments', 'flags', 'move', 'draft', 'send'],
	}
	assert.deepEqual(plain(Levels.levels('mail', operations)), Object.keys(expected))
	for (const [level, allowed] of Object.entries(expected)) {
		assert.deepEqual(plain(Levels.operationsFor('mail', operations, level)), allowed)
		const effective = Object.fromEntries(operations.map(op => [op, allowed.includes(op)]))
		assert.equal(Levels.levelOf('mail', operations, effective), level)
		assert.equal(Levels.levelOf('mail', operations, { ...effective, tags: true }), 'custom')
		const target = plain(Levels.targetFor('mail', operations, level))
		if (level === 'none') assert.deepEqual(target, effective)
		else {
			assert.equal(Object.hasOwn(target, 'tags'), false)
			assert.deepEqual(Object.keys(target).filter(op => target[op]), allowed)
		}
	}
	for (const removed of ['full', 'attach_files', 'folders']) {
		assert.throws(() => Levels.operationsFor('mail', operations, removed), /Unknown level/)
	}
})

test('a migrated granular Mail policy stays Custom and keeps its effective operations', () => {
	const Levels = load(['admin-levels.js']).McpAdminLevels
	const operations = mailOperations()
	const effective = { read: true, read_attachments: true, save_attachments: false, flags: true, move: false, draft: false, send: false, tags: false }
	assert.equal(Levels.levelOf('mail', operations, effective), 'custom')
	assert.equal(Levels.levelOf('mail', operations, { ...effective, flags: null }), 'unknown')
})

test('the Mail names apply only to the Mail tier count, and other modules keep the general names', () => {
	const Levels = load(['admin-levels.js']).McpAdminLevels
	assert.deepEqual(plain(Levels.tierNames('mail', 4)), ['read', 'modify', 'draft', 'send'])
	assert.equal(Levels.tierNames('mail', 3), null)
	assert.equal(Levels.tierNames('files', 3), null)
	assert.deepEqual(plain(Levels.levels('files', ['read', 'edit', 'share'])), ['none', 'read', 'edit', 'full'])
})

test('the matrix, groups and inspector all use the Mail operation labels', () => {
	const Grants = load(['admin-levels.js']).McpAdminMailGrants
	for (const operation of mailOperations()) assert.match(Grants.operationHint('mail', operation), /starts off/)
	assert.match(Grants.operationHint('mail', 'read'), /list, search and read messages/)
	assert.match(Grants.operationHint('mail', 'read_attachments'), /text of attachments/)
	assert.match(Grants.operationHint('mail', 'save_attachments'), /Mail 5\.10\.11/)
	assert.match(Grants.operationHint('mail', 'draft'), /Files read and Mail 5\.12\.5/)
	assert.match(Grants.operationHint('mail', 'send'), /new messages, replies and existing drafts/)
	assert.match(Grants.operationHint('mail', 'tags'), /also needs Mail read/)
	assert.equal(Grants.operationHint('mail', 'other'), null)
	assert.equal(Grants.operationHint('files', 'read'), null)
	assert.deepEqual(plain(Grants.operationLabels()), { read_attachments: 'read attachments', save_attachments: 'save attachments' })
	for (const file of ['admin-grants.js', 'admin-groups.js', 'admin-inspector.js']) {
		assert.match(require('./AdminManifest.cjs').script(file), /mailGrants\?\.operationLabels\(\)/, file)
	}
	const template = require('./AdminTemplates.cjs').read(path.join(root, 'templates/admin.php'), 'utf8')
	assert.equal(template.indexOf("'admin-level-names'"), -1)
	assert.equal(template.indexOf("'admin-mail-grants'"), -1)
	assert.ok(require('./AdminManifest.cjs').loadsBefore('admin/admin-levels.js', 'admin/admin-grants.js'))
})

test('each Mail write asks first and explains its relevant effects', () => {
	const asked = []
	const context = { t: (app, text) => text, confirm: (text) => { asked.push(text); return false } }
	vm.runInNewContext(require('./AdminManifest.cjs').script('admin-levels.js'), context)
	const Grants = context.McpAdminMailGrants
	const warnings = {
		save_attachments: /attachment bytes into Files/,
		flags: /hidden instructions/,
		move: /move them to other folders/,
		draft: /copy readable Files into mail drafts/,
		send: /send messages, which cannot be undone/,
		tags: /other folders or accounts/,
	}
	assert.deepEqual(plain(Grants.WRITE_OPERATIONS), Object.keys(warnings))
	for (const operation of ['read', 'read_attachments']) {
		assert.equal(Grants.confirmWrites([{ module: 'mail', operation }]), true)
	}
	assert.equal(Grants.writeWarning([{ module: 'files', operation: 'move' }]), null)
	assert.deepEqual(asked, [])
	for (const [operation, expected] of Object.entries(warnings)) {
		assert.match(Grants.writeWarning([{ module: 'mail', operation }]), expected)
		assert.equal(Grants.confirmWrites([{ module: 'mail', operation }]), false)
	}
	assert.equal(asked.length, Object.keys(warnings).length)
})

test('every way of granting asks before a Mail write: matrix cell, bulk, popover and group policy', () => {
	const read = (file) => require('./AdminManifest.cjs').script(file)
	assert.match(read('admin-grants.js'), /mailGrants\.confirmWrites\(\[\{ module, operation: body\.operation \}\]\)/, 'matrix cell')
	assert.match(read('admin-grants.js'), /mailGrants\.writeWarning\(plan\.changes\.filter/, 'bulk change')
	assert.match(read('admin-level-popover.js'), /mailGrants\.confirmWrites\(commands\.filter\(\(command\) => command\.state === 'allow'\)\)/, 'popover')
	assert.match(read('admin-groups.js'), /action === 'save' && window\.OCA\.Mcp\.Admin\.mailGrants && !window\.OCA\.Mcp\.Admin\.mailGrants\.confirmWrites\(/, 'group policy')
})
