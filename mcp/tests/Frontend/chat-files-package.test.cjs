/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const assert = require('node:assert/strict')
const test = require('node:test')
const { extractMember } = require('./extract-bundle.cjs')
const { mountFiles } = require('./files-browser-sandbox.cjs')
const sample = require('./fixtures/files-browser.cjs')

const archive = process.env.MCP_PACKAGE
const skip = archive === undefined ? 'MCP_PACKAGE is needed to exercise the installed HTML' : false
const turn = () => new Promise(setImmediate)

async function start(result = sample.root, locale = 'en', hostCapabilities = { serverTools: {} }) {
	const html = extractMember(archive, 'mcp/js/mcp-chat-files.html')
	const view = mountFiles(html, { name: 'Nextcloud de exemplo', accent: '#ffeb3b' })
	assert.equal(view.last.method, 'ui/initialize')
	view.deliver({ id: view.last.id, result: {
		protocolVersion: '2026-01-26', hostCapabilities, hostContext: { locale, theme: 'light' },
	} })
	await turn()
	assert.equal(view.last.method, 'ui/notifications/initialized')
	if (result) view.deliver({ method: 'ui/notifications/tool-result', params: result })
	return { view, html }
}

async function answer(view, name, args, result) {
	const call = view.last
	assert.equal(call.method, 'tools/call')
	assert.deepEqual(call.params, { name, arguments: args })
	view.deliver({ id: call.id, result })
	await turn()
}

test('the installed Files browser opens folders and previews with native buttons', { skip }, async () => {
	const { view, html } = await start(sample.root, 'pt-BR')
	assert.match(html, /connect-src 'none'; img-src data:/)
	assert.doesNotMatch(html, /\bfetch\s*\(|<(?:script|img)[^>]+src="https?:/i)
	assert.match(html, /<li><button class="mcp-entry" type="button">/)
	assert.equal(view.title, 'Arquivos')
	assert.equal(view.rows[0].querySelector('strong').textContent, 'Contratos')
	view.press(view.rows[0].querySelector('button'))
	await answer(view, 'files_list', { path: sample.directory, offset: 0, limit: 25 }, sample.contractFiles)
	assert.equal(view.focus, view.get('location'))
	assert.equal(view.get('location').textContent, sample.directory.split('/').at(-1))

	view.press(view.rows[0].querySelector('button'))
	assert.equal(view.focus, view.get('preview-name'))
	await answer(view, 'files_image_view', { path: sample.imagePath, max_size: 768 }, sample.imagePreview)
	assert.equal(view.get('image').getAttribute('src'), 'data:image/png;base64,' + sample.imagePreview.content[0].data)
	view.press(view.get('close'))
	assert.equal(view.focus, view.rows[0].querySelector('button'))

	const text = '<b>Exemplo</b>' + 'á'.repeat(2000)
	view.press(view.rows[1].querySelector('button'))
	await answer(view, 'files_read', { path: sample.textPath }, { content: [{ type: 'text', text }] })
	assert.equal(view.get('text').textContent, text.slice(0, 2000))
	assert.equal(view.get('preview-status').textContent, 'Trecho do texto')
	assert.equal(view.get('image').getAttribute('src'), undefined)
	view.press(view.get('select'))
	assert.equal(view.last.method, 'ui/message')
	view.deliver({ id: view.last.id, error: { code: -32601, message: 'Host cannot send messages' } })
	await turn()
	assert.equal(view.last.method, 'ui/update-model-context')
	assert.deepEqual(view.last.params, { structuredContent: { selected_file: { id: sample.textFile.id, path: sample.textPath } } })
	view.deliver({ id: view.last.id, result: {} })
	await turn()
	assert.equal(view.get('preview-status').textContent, 'Arquivo selecionado para o chat.')
	assert.equal(view.get('select').disabled, true)
	assert.equal(view.messages.filter((message) => message.method === 'ui/message').length, 1)

	view.press(view.get('close'))
	view.get('query').value = 'revisão & #02'
	view.press(view.get('query'))
	const search = { structuredContent: { filesBrowser: { kind: 'search', query: view.get('query').value, entries: [sample.textFile] } } }
	await answer(view, 'files_search', { query: view.get('query').value }, search)
	assert.equal(view.rows[0].querySelector('.path').textContent, sample.textPath)
	assert.equal(view.rows[0].querySelector('.path').hidden, false)
	view.press(view.get('back'))
	await answer(view, 'files_list', { path: sample.directory, offset: 0, limit: 25 }, sample.contractFiles)
})

test('the Files view paginates, ignores cancelled replies, and follows live locale and theme', { skip }, async () => {
	const rows = Array.from({ length: 9 }, (_, index) => sample.row(String(index + 1), '/Arquivo ' + index, 'text/plain', 100, 'Thu, 10 Dec 2026 14:10:00 GMT'))
	const page = sample.folder('/', rows, { offset: 0, limit: 9, nextOffset: 9 })
	const { view } = await start(page)
	assert.equal(view.title, 'Files')
	assert.equal(view.rows.length, 8)
	assert.equal(view.root.style.get('--mcp-accent'), 'var(--mcp-text)')
	view.press(view.get('next'))
	assert.equal(view.rows.length, 1)
	assert.equal(view.get('range').textContent, '9–9')
	view.press(view.get('next'))
	const cancelled = view.last
	assert.deepEqual(cancelled.params, { name: 'files_list', arguments: { path: '/', offset: 9, limit: 9 } })
	view.deliver({ method: 'ui/notifications/tool-cancelled' })
	assert.equal(view.get('status').textContent, 'Could not load files.')
	view.press(view.get('next'))
	const second = sample.folder('/', [sample.textFile], { offset: 9, limit: 9, nextOffset: null })
	view.deliver({ id: cancelled.id, result: sample.root })
	await answer(view, 'files_list', { path: '/', offset: 9, limit: 9 }, second)
	assert.equal(view.get('range').textContent, '10–10')
	assert.equal(view.get('next').disabled, true)
	view.press(view.get('previous'))
	await answer(view, 'files_list', { path: '/', offset: 0, limit: 9 }, page)
	assert.equal(view.get('range').textContent, '9–9')

	view.deliver({ method: 'ui/notifications/host-context-changed', params: { theme: 'dark', locale: 'es-MX' } })
	assert.equal(view.root.dataset.theme, 'dark')
	assert.equal(view.root.style.get('--mcp-accent'), '#ffeb3b')
	assert.equal(view.title, 'Archivos')
	view.deliver({ method: 'ui/notifications/host-context-changed', params: { locale: 'de-DE' } })
	assert.equal(view.root.lang, 'de')
	assert.equal(view.title, 'Dateien')
})

test('initial cancellation releases loading and ignores a late result', { skip }, async () => {
	const { view } = await start(null)
	assert.equal(view.get('status').textContent, 'Loading files…')
	view.deliver({ method: 'ui/notifications/tool-cancelled' })
	view.deliver({ method: 'ui/notifications/tool-result', params: sample.root })
	assert.equal(view.get('status').textContent, 'Could not load files.')
	view.press(view.get('root'))
	await answer(view, 'files_list', { path: '/', offset: 0, limit: 25 }, sample.root)
	assert.equal(view.get('status').textContent, '')
})

test('a legacy list requests a page for the original path, or points to the text in chat', { skip }, async () => {
	const listText = { content: [{ type: 'text', text: '[{"name":"Proposta.docx"}]' }] }
	const { view } = await start(null)
	const path = '/Orçamento & revisão #02'
	view.deliver({ method: 'ui/notifications/tool-input', params: { arguments: { path } } })
	view.deliver({ method: 'ui/notifications/tool-result', params: listText })
	await answer(view, 'files_list', { path, limit: 25 }, sample.folder(path, [sample.textFile]))
	assert.equal(view.get('location').textContent, path.split('/').at(-1))

	const { view: readOnlyHost } = await start(listText, 'pt-BR', {})
	assert.equal(readOnlyHost.get('status').textContent, 'Veja a lista de arquivos no chat.')
	assert.equal(readOnlyHost.last.method, 'ui/notifications/initialized')
})

test('the previous page stops at the current offset when it is smaller than the page size', { skip }, async () => {
	const current = sample.folder('/', [sample.textFile], { offset: 3, limit: 25, nextOffset: null })
	const earlier = sample.folder('/', sample.root.structuredContent.filesBrowser.entries, { offset: 0, limit: 3, nextOffset: 3 })
	const { view } = await start(current)
	view.press(view.get('previous'))
	await answer(view, 'files_list', { path: '/', offset: 0, limit: 3 }, earlier)
	assert.equal(view.get('range').textContent, '1–3')
})

test('the initial tool result can arrive after loading is released until navigation begins', { skip }, async () => {
	const { view } = await start(null)
	;[...view.timers.values()][0]()
	assert.equal(view.get('status').textContent, 'See the file list in the chat.')
	assert.equal(view.get('root').disabled, false)
	view.deliver({ method: 'ui/notifications/tool-result', params: sample.root })
	assert.equal(view.rows.length, 3)
	assert.equal(view.get('status').textContent, '')

	const { view: withoutTools } = await start(null, 'en', {})
	;[...withoutTools.timers.values()][0]()
	assert.equal(withoutTools.get('status').textContent, 'See the file list in the chat.')
	assert.equal(withoutTools.get('root').disabled, true)

	const { view: navigated } = await start(null)
	;[...navigated.timers.values()][0]()
	navigated.press(navigated.get('root'))
	navigated.deliver({ method: 'ui/notifications/tool-result', params: sample.contractFiles })
	assert.equal(navigated.rows.length, 0)
	await answer(navigated, 'files_list', { path: '/', offset: 0, limit: 25 }, sample.root)
	assert.equal(navigated.rows.length, 3)
})

test('dates use the local day near midnight UTC and file sizes show gigabytes', { skip }, async () => {
	const savedZone = process.env.TZ
	process.env.TZ = 'America/Sao_Paulo'
	try {
		const file = sample.row('700', '/Example.pdf', 'application/pdf', 3 * 1024 ** 3, 'Thu, 10 Dec 2026 01:30:00 GMT')
		const { view } = await start(sample.folder('/', [file]))
		const expectedDate = new Intl.DateTimeFormat('en', {
			year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short',
			timeZone: 'America/Sao_Paulo',
		}).format(new Date(file.mtime))
		assert.match(expectedDate, /Dec 9, 2026/)
		assert.equal(view.rows[0].querySelector('.details').textContent, '3 GB · ' + expectedDate)
	} finally {
		if (savedZone === undefined) delete process.env.TZ
		else process.env.TZ = savedZone
	}
})

test('tree results can be paged locally and selected when the host cannot proxy tools', { skip }, async () => {
	const rows = [...sample.root.structuredContent.filesBrowser.entries, ...Array.from({ length: 9 }, () => sample.textFile)]
	const result = { structuredContent: { filesBrowser: { kind: 'tree', path: '/', entries: rows, truncated: true } } }
	const { view } = await start(result, 'en', {})
	assert.match(view.get('status').textContent, /reached its result limit/)
	assert.equal(view.rows[0].querySelector('button').disabled, true)
	view.press(view.get('next'))
	assert.equal(view.rows.length, 4)
	view.press(view.rows[0].querySelector('button'))
	assert.equal(view.get('preview-status').textContent, 'Preview unavailable.')
	assert.equal(view.last.method, 'ui/notifications/initialized')
	view.press(view.get('select'))
	assert.equal(view.last.method, 'ui/message')
	view.deliver({ id: view.last.id, error: { code: -32601, message: 'Host cannot send messages' } })
	await turn()
	assert.equal(view.last.method, 'ui/update-model-context')
	view.deliver({ id: view.last.id, result: {} })
	await turn()
})

test('file selection sends a visible localized message and only falls back if the host refuses', { skip }, async () => {
	for (const [locale, text, response] of [
		['en', 'I selected the file ', { result: {} }],
		['pt-BR', 'Escolhi o arquivo ', { result: {} }],
		['es', 'Elegí el archivo ', { result: { isError: true } }],
		['de', 'Ich habe die Datei ', { error: { code: -32000, message: 'Unsupported' } }],
	]) {
		const { view } = await start(sample.contractFiles, locale, { serverTools: {} })
		view.press(view.rows[1].querySelector('button'))
		await answer(view, 'files_read', { path: sample.textPath }, sample.textPreview)
		assert.equal(view.get('trail').querySelectorAll('button')[0].textContent, sample.directory.slice(1))
		view.press(view.get('select'))
		const call = view.last
		assert.equal(call.method, 'ui/message')
		assert.deepEqual(call.params, { role: 'user', content: [
			{ type: 'text', text: text + sample.textPath + (locale === 'de' ? ' ausgewählt' : '') },
		] })
		view.deliver({ id: call.id, ...response })
		await turn()
		if (locale === 'es' || locale === 'de') {
			assert.equal(view.last.method, 'ui/update-model-context')
			assert.deepEqual(view.last.params.structuredContent.selected_file, { id: sample.textFile.id, path: sample.textPath })
			view.deliver({ id: view.last.id, result: {} })
			await turn()
		} else {
			assert.equal(view.last, call)
		}
		assert.equal(view.get('select').disabled, true)
		view.press(view.get('trail').querySelectorAll('button')[0])
		assert.equal(view.get('preview').hidden, true)
	}
})
