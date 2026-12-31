/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * Tests of the Forms column of the admin page: GrantCatalog::CATALOG offers Forms reading, results, creating and editing,
 * src/admin/admin-levels.js keeps response reading independent from the writing preset, and every place that
 * names a module names Forms.
 */
const { test } = require('node:test')
const assert = require('node:assert/strict')
const vm = require('./AdminContext.cjs')
const fs = require('node:fs')
const path = require('node:path')

const root = path.join(__dirname, '../..')
const plain = (value) => JSON.parse(JSON.stringify(value))

/**
 * The level scripts in one context, in the order the template loads them.
 *
 * @return {object} the levels
 */
function levels() {
	const context = { t: (app, text) => text }
	for (const file of ['admin-levels.js']) {
		vm.runInNewContext(require('./AdminManifest.cjs').script(file), context)
	}
	return context.McpAdminLevels
}

/** @return {string[]} GrantCatalog::CATALOG['forms'], read from the PHP source */
function formsOperations() {
	const policy = fs.readFileSync(path.join(root, 'lib/Access/Grants/GrantCatalog.php'), 'utf8')
	const line = policy.match(/'forms' => \[([^\]]*)\]/)
	assert.ok(line, 'the Forms entry of GrantCatalog::CATALOG')
	return [...line[1].matchAll(/'([\w.]+)'/g)].map((match) => match[1])
}

test('Forms writing never implicitly grants response reading', () => {
	const Levels = levels()
	const operations = formsOperations()
	assert.deepEqual(operations, ['read', 'results', 'create', 'edit', 'settings', 'share', 'link', 'delete'])
	assert.deepEqual(plain(Levels.levels('forms', operations)), ['none', 'read', 'forms_write', 'forms_write_results'])
	assert.deepEqual(plain(Levels.operationsFor('forms', operations, 'read')), ['read'])
	assert.deepEqual(plain(Levels.operationsFor('forms', operations, 'forms_write')), ['read', 'create', 'edit'])
	assert.deepEqual(plain(Levels.operationsFor('forms', operations, 'forms_write_results')), operations)
	const prior = { read: true, results: false, create: true, edit: true, settings: false, share: false, link: false, delete: false }
	const copy = plain(prior)
	assert.equal(Levels.levelOf('forms', operations, prior), 'forms_write')
	assert.deepEqual(prior, copy, 'rendering never rewrites a stored policy')
	assert.equal(Levels.levelOf('forms', operations, { read: true, results: true, create: false, edit: false, settings: false, share: false, link: false, delete: false }), 'custom', 'responses alone remains granular')
	assert.equal(Levels.levelOf('forms', operations, { read: true, results: true, create: true, edit: true, settings: false, share: false, link: false, delete: false }), 'custom', 'old Full does not imply the settings grant')
	assert.equal(Levels.levelOf('forms', operations, { read: true, results: false, create: false, edit: false, settings: false, share: false, link: false, delete: false }), 'read', 'old/default read remains read')
})

test('every module label map names Forms', () => {
	for (const file of ['admin-grants.js', 'admin-groups.js', 'admin-inspector.js']) {
		const source = require('./AdminManifest.cjs').script(file)
		assert.match(source, /forms: t\('mcp', 'Forms'\)/, file)
	}
})

/** Builds only the public popover planning functions; no DOM actions or HTTP are needed to discriminate commands.
 * @return {object} Public planner and its synthetic user.
 */
function planner() {
	const user = { uid: 'alice', grants: { forms: { read: true, results: false, create: false, edit: false, settings: false, share: false, link: false, delete: false } } }
	const document = { getElementById: () => ({ addEventListener() {} }), addEventListener() {} }
	const context = { document, t: (app, text) => text }
	context.window = { McpAdminMatrix: { data: () => ({ catalog: { forms: formsOperations() } }) }, addEventListener() {} }
	for (const file of ['admin-levels.js', 'admin-level-popover.js']) {
		vm.runInNewContext(require('./AdminManifest.cjs').script(file), context)
	}
	return { api: context.window.McpLevelPopover, user }
}

test('popover commands grant writes without results and grant results only when explicitly selected', () => {
	const { api, user } = planner()
	assert.deepEqual(plain(api.planLevel(user, 'forms', 'forms_write', null)), [
		{ uid: 'alice', module: 'forms', operation: 'create', state: 'allow' },
		{ uid: 'alice', module: 'forms', operation: 'edit', state: 'allow' },
	])
	assert.deepEqual(plain(api.planOperation(user, 'forms', 'results', 'allow')), [{ uid: 'alice', module: 'forms', operation: 'results', state: 'allow' }])
	const full = plain(api.planLevel(user, 'forms', 'forms_write_results', null))
	assert.ok(full.some((command) => command.operation === 'results' && command.state === 'allow'))
	assert.ok(full.some((command) => command.operation === 'settings' && command.state === 'allow'))
	assert.ok(full.some((command) => command.operation === 'share' && command.state === 'allow'))
	assert.ok(full.some((command) => command.operation === 'link' && command.state === 'allow'))
	assert.ok(full.some((command) => command.operation === 'delete' && command.state === 'allow'))
})

test('results labels use translation in all admin paths and combined presets have explicit names', () => {
	for (const file of ['admin-grants.js', 'admin-groups.js', 'admin-inspector.js']) {
		const source = require('./AdminManifest.cjs').script(file)
		assert.match(source, /results: t\('mcp', 'results'\)/, file)
	}
	for (const file of ['admin-grants.js', 'admin-groups.js', 'admin-level-popover.js', 'admin-inspector.js']) {
		assert.match(require('./AdminManifest.cjs').script(file), /forms_write_results: t\('mcp', 'Read responses, write and share forms, delete empty forms, manage public links, close and archive forms, and configure confirmation emails'\)/)
	}
	const hint = 'Reserved for reading responses allowed by native Forms permissions; starts off'
	assert.ok(require('./AdminManifest.cjs').script('admin-grants.js').includes(hint))
	for (const locale of ['pt_BR', 'es', 'de']) {
		const translations = JSON.parse(fs.readFileSync(path.join(root, 'l10n', locale + '.json'), 'utf8')).translations
		assert.notEqual(translations.results, 'results')
		assert.ok(translations[hint])
		assert.ok(translations['Read responses, write and share forms, delete empty forms, manage public links, close and archive forms, and configure confirmation emails'])
	}
})
