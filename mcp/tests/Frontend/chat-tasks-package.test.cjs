/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const assert = require('node:assert/strict')
const test = require('node:test')
const { extractMember } = require('./extract-bundle.cjs')
const { startReadView, replyToRead, turn } = require('./read-view-sandbox.cjs')
const { tasks, calendar, taskResult } = require('./fixtures/tasks-view.cjs')
const archive = process.env.MCP_PACKAGE
const skip = archive === undefined ? 'MCP_PACKAGE is needed to exercise the installed HTML' : false
const html = () => extractMember(archive, 'mcp/js/mcp-chat-tasks.html')
const message = { message: { text: {} } }
const host = { ...message, serverTools: {} }
const replies = (view) => view.messages.filter(({ method }) => method === 'ui/message')

test('groups admitted rows by civil date and keeps undated tasks', { skip }, async () => {
	const view = await startReadView(html(), taskResult(), host, 'pt-BR', 'dark')
	assert.equal(view.root.dataset.theme, 'dark')
	assert.equal(view.get('tasks-zone').textContent, 'America/Sao_Paulo')
	assert.deepEqual(view.get('tasks-rows').children.map((section) => section.children[0].textContent),
		['Atrasadas', 'Hoje', 'Próximos dias', 'Sem prazo'])
	assert.match(view.get('tasks-rows').textContent, /17:00/)
	assert.match(view.get('tasks-rows').textContent, /21:30/)
	assert.match(view.get('tasks-rows').textContent, /Prioridade alta/)
	assert.equal(view.descendants(view.get('tasks-rows')).find((node) => node.tag === 'time').dataset.overdue, 'true')
	view.press('tasks-today')
	assert.equal(view.get('tasks-today').getAttribute('aria-pressed'), 'true')
	assert.equal(view.get('tasks-rows').children.length, 1)
	assert.match(view.get('tasks-rows').textContent, /Call the example client/)
	assert.doesNotMatch(view.get('tasks-rows').textContent, /Send monthly report/)
	assert.equal(view.messages.filter(({ method }) => method === 'tools/call').length, 0)
})

test('completed filter preserves scoped arguments and a filtered empty page still allows the next page', { skip }, async () => {
	const refinements = { category: 'Work', parent: 'parent', limit: 2 }
	const view = await startReadView(html(), taskResult(tasks.slice(0, 2), { ...refinements, nextOffset: 2 }), host)
	view.press('tasks-completed')
	await replyToRead(view, { name: 'tasks_list_tasks', arguments: { calendar, ...refinements, offset: 0, include_completed: true } },
		taskResult(tasks.slice(0, 2), { ...refinements, nextOffset: 2, includeCompleted: true }))
	assert.equal(view.get('tasks-rows').textContent, 'No tasks on this page.')
	assert.equal(view.get('tasks-next').getAttribute('aria-disabled'), 'false')
	view.press('tasks-next')
	const completed = { ...tasks[2], status: 'COMPLETED' }
	await replyToRead(view, { name: 'tasks_list_tasks', arguments: { calendar, ...refinements, offset: 2, include_completed: true } },
		taskResult([completed], { ...refinements, offset: 2, includeCompleted: true }))
	assert.match(view.get('tasks-rows').textContent, /Call the example client/)
	assert.equal(view.get('tasks-complete-0'), undefined)
	assert.equal(view.get('tasks-next').getAttribute('aria-disabled'), 'true')
	assert.equal(view.active.id, 'tasks-next')
	view.press('tasks-previous')
	await replyToRead(view, { name: 'tasks_list_tasks', arguments: { calendar, ...refinements, offset: 0, include_completed: true } },
		taskResult(tasks.slice(0, 2), { ...refinements, nextOffset: 2, includeCompleted: true }))
	assert.equal(view.get('tasks-rows').textContent, 'No tasks on this page.')
})

test('trusted actions request a plan or use in chat without a write or a context fallback', { skip }, async () => {
	const view = await startReadView(html(), taskResult([tasks[0]]), host, 'pt-BR')
	assert.match(html(), /connect-src 'none'/)
	view.get('tasks-complete-0').emit('click', { isTrusted: false })
	assert.equal(replies(view).length, 0)
	view.press('tasks-complete-0')
	assert.deepEqual(view.last.params, { role: 'user', content: [{ type: 'text',
		text: 'Quero concluir a tarefa “Send monthly report” da lista “Personal”. Mostre o plano antes de concluir.' }] })
	view.deliver({ id: view.last.id, result: {} })
	await turn()
	assert.equal(view.active.id, 'tasks-complete-0')
	view.press('tasks-use-0')
	assert.deepEqual(view.last.params.content, [{ type: 'text', text: 'Quero usar a tarefa “Send monthly report” da lista “Personal” nesta conversa.' }])
	view.deliver({ id: view.last.id, error: { code: -32601 } })
	await turn()
	assert.match(view.get('tasks-status').textContent, /recusou/)
	assert.equal(replies(view).length, 2)
	assert(!view.messages.some(({ method }) => method === 'tools/call' || method === 'ui/update-model-context'))
})

test('detail is plain text, and absent host capabilities keep local filtering only', { skip }, async () => {
	const task = { ...tasks[0], description: '<img src="https://example.invalid/pixel">\nDescription', recurring: true }
	const detail = await startReadView(html(), taskResult([task], { mode: 'detail' }), message)
	assert.equal(detail.get('tasks-filter').hidden, true)
	assert.equal(detail.get('tasks-pagination').hidden, true)
	assert.match(detail.get('tasks-rows').textContent, /<img src="https:/)
	assert(!detail.descendants(detail.get('tasks-rows')).some((node) => node.tag === 'img'))
	assert.equal(detail.get('tasks-complete-detail'), undefined)
	assert.equal(detail.get('tasks-use-detail').tag, 'button')
	const bare = await startReadView(html(), taskResult(), { message: { image: {} } })
	assert.equal(bare.get('tasks-pagination').hidden, true)
	assert.equal(bare.get('tasks-use-0'), undefined)
	bare.press('tasks-completed')
	assert.equal(bare.get('tasks-rows').textContent, 'No tasks on this page.')
	assert.equal(bare.messages.length, 2)
})

test('localized labels cap both names before sending and disclose a shortened label without disclosing the UID', { skip }, async () => {
	for (const [locale, start, close, titleNote, listNote] of [
		['en', 'I want to use', '”', 'The task title was shortened.', 'The list name was shortened.'],
		['pt-BR', 'Quero usar', '”', 'O título da tarefa foi abreviado.', 'O nome da lista foi abreviado.'],
		['es', 'Quiero usar', '»', 'Se acortó el título de la tarea.', 'Se acortó el nombre de la lista.'],
		['de', 'Ich möchte', '“', 'Der Aufgabentitel wurde gekürzt.', 'Der Listenname wurde gekürzt.'],
	]) {
		const shortTitle = 'A'.repeat(119) + '…' + close
		const shortList = 'Z'.repeat(119) + '…' + close
		const task = { ...tasks[0], uid: 'opaque-task-uid', summary: 'A'.repeat(121) }
		const view = await startReadView(html(), taskResult([task], { listName: 'Z'.repeat(121) }), message, locale)
		view.press('tasks-use-0')
		const text = view.last.params.content[0].text
		assert(text.startsWith(start))
		for (const expected of [shortTitle, shortList, titleNote, listNote, 'UID']) assert(text.includes(expected))
		assert.doesNotMatch(text, /opaque-task-uid|remote\.php/)
	}
})

test('unsafe Unicode and quote delimiters in the title or list leave no action to send', { skip }, async () => {
	const controls = ['\u{E0041}', '\u200B', '\u2028', '“', '”']
	for (const [locale, quote] of [['en', '”'], ['pt-BR', '”'], ['es', '»'], ['de', '„']]) {
		for (const code of locale === 'en' ? controls : [quote]) {
			for (const field of ['title', 'list']) {
				const task = { ...tasks[0], summary: tasks[0].summary + (field === 'title' ? code : '') }
				const listName = 'Personal' + (field === 'list' ? code : '')
				const view = await startReadView(html(), taskResult([task], { listName }), message, locale)
				assert.equal(view.get('tasks-use-0'), undefined)
				assert.equal(view.get('tasks-complete-0'), undefined)
				assert.equal(replies(view).length, 0)
				assert.match(view.get('tasks-rows').textContent, /Send monthly report/)
			}
		}
	}
})

test('cancellation clears the old page and ignores its pending response', { skip }, async () => {
	const view = await startReadView(html(), taskResult([tasks[0]], { nextOffset: 5 }), host)
	view.press('tasks-next')
	const call = view.last
	view.deliver({ method: 'ui/notifications/tool-cancelled', params: {} })
	view.deliver({ id: call.id, result: taskResult([tasks[1]]) })
	await turn()
	assert.equal(view.get('tasks-view').hidden, true)
	assert.equal(view.get('tasks-status').textContent, 'Cancelled')
	assert.equal(view.get('tasks-rows').textContent, '')
})
