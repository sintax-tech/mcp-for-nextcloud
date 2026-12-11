/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const assert = require('node:assert/strict')
const test = require('node:test')
const { extractMember } = require('./extract-bundle.cjs')
const { startReadView, replyToRead, turn } = require('./read-view-sandbox.cjs')
const { agenda, events, calendar, from } = require('./fixtures/read-views.cjs')
const archive = process.env.MCP_PACKAGE
const skip = archive === undefined ? 'MCP_PACKAGE is needed to exercise the installed HTML' : false
const html = () => extractMember(archive, 'mcp/js/mcp-chat-agenda.html')

test('Agenda keeps redacted rows, dates and actor participation distinct', { skip }, async () => {
	const view = await startReadView(html(), agenda(), { serverTools: {}, message: { text: {} } }, 'pt-BR', 'dark')
	const days = view.get('agenda-days')
	const rows = view.descendants(days).filter(({ className }) => className === 'agenda-event')
	assert.equal(rows.length, 4)
	assert.equal(rows[0].dataset.muted, 'true')
	assert.match(rows[0].textContent, /Dia inteiro/)
	assert.match(view.get('agenda-event-0').getAttribute('aria-label'), /dezembro.*Você participa/)
	assert.equal(rows.at(-1).tag, 'div')
	assert.match(rows.at(-1).textContent, /Evento sem detalhes/)
	assert.equal(view.get('agenda-zone').textContent, 'UTC')
	assert.equal(view.root.dataset.theme, 'dark')
	view.press('agenda-event-0')
	assert.equal(view.last.method, 'ui/message')
	assert.match(view.last.params.content[0].text, /Escolhi o evento .*Product planning/)
	view.deliver({ id: view.last.id, result: {} })
	await turn()
	assert.equal(view.active.id, 'agenda-event-0')
	assert.equal(view.get('agenda-status').textContent, 'Enviado para o chat')
})

test('Agenda navigation reuses the admitted calendar and honours host cancellation', { skip }, async () => {
	const view = await startReadView(html(), agenda(events, { calendar }), { serverTools: {} })
	const oneDay = { from, to: '2026-12-11T00:00:00+00:00', calendar }
	view.press('agenda-day')
	await replyToRead(view, { name: 'calendar_list_events', arguments: oneDay }, agenda(events.slice(0, 2), { ...oneDay, mode: 'day' }))
	assert.equal(view.get('agenda-day').getAttribute('aria-pressed'), 'true')
	assert.equal(view.get('agenda-days').children.length, 1)
	view.press('agenda-next')
	const call = view.last
	assert.deepEqual(call.params.arguments, { from: oneDay.to, to: '2026-12-12T00:00:00+00:00', calendar })
	view.deliver({ method: 'ui/notifications/tool-cancelled', params: {} })
	view.deliver({ id: call.id, result: agenda([]) })
	await turn()
	assert.equal(view.get('agenda-status').textContent, 'Cancelled')
	assert.match(view.get('agenda-days').textContent, /Product planning/)
})

test('Agenda supports four locales and falls back to model context without text messages', { skip }, async () => {
	const labels = ['Event without details', 'Evento sem detalhes', 'Evento sin detalles', 'Termin ohne Details']
	for (const [index, locale] of ['en', 'pt-BR', 'es', 'de'].entries()) {
		const view = await startReadView(html(), agenda(), { message: { image: {} } }, locale)
		assert(view.get('agenda-navigation').hidden)
		assert(view.get('agenda-days').textContent.includes(labels[index]))
		view.press('agenda-event-0')
		assert.equal(view.last.method, 'ui/update-model-context')
		assert.equal(view.last.params.structuredContent.selected_event.uid, 'planning')
		assert.equal(view.messages.filter(({ method }) => method === 'tools/call').length, 0)
	}
})

test('a rejected visible message falls back to the same occurrence', { skip }, async () => {
	const event = { ...events[0], recurrenceId: '2026-12-03T13:30:00Z' }
	const view = await startReadView(html(), agenda([event]), { message: { text: {} } })
	view.press('agenda-event-0')
	view.deliver({ id: view.last.id, error: { code: -32601 } })
	await turn()
	assert.equal(view.last.method, 'ui/update-model-context')
	assert.equal(view.last.params.structuredContent.selected_event.recurrenceId, event.recurrenceId)
})

test('the visible choice uses the row’s wall time and calendar display name', { skip }, async () => {
	const event = events[0]
	const view = await startReadView(html(), agenda([event], { timeZone: 'America/Sao_Paulo' }), { message: { text: {} } }, 'pt-BR')
	const time = view.get('agenda-event-0').children[0].textContent
	assert.match(time, /10:30/)
	view.press('agenda-event-0')
	const text = view.last.params.content[0].text
	assert(text.includes(time))
	assert(text.includes(event.calendarName))
	assert(!text.includes(event.start))
	assert(!text.includes(event.calendar))
	view.deliver({ id: view.last.id, error: { code: -32601 } })
	await turn()
	assert.equal(view.last.params.structuredContent.selected_event.start, event.start)
	assert.equal(view.last.params.structuredContent.selected_event.calendar, event.calendar)
})
