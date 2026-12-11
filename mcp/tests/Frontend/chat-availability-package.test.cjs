/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const assert = require('node:assert/strict')
const test = require('node:test')
const vm = require('node:vm')
const { extractMember } = require('./extract-bundle.cjs')
const { agendaFixture } = require('./fixtures/calendar-availability.cjs')

const archive = process.env.MCP_PACKAGE
const skip = archive === undefined ? 'MCP_PACKAGE is needed to exercise the installed HTML' : false
const unavailable = 'Could not check availability.'

/** Minimal DOM and MCP Apps sandbox parent for the actual installed script. */
async function mount({ locale = 'en', message = true, serverTools = true } = {}) {
	const html = extractMember(archive, 'mcp/js/mcp-chat-availability.html')
	const dictionary = html.match(/id="mcp-translations">([^<]*)<\/script>/)[1]
	const script = html.match(/<script>([\s\S]*?)<\/script>/)[1]
	const fixture = agendaFixture()
	const nodes = new Map()
	const events = new Map()
	const sends = []
	const host = { postMessage: (payload) => sends.push(structuredClone(payload)) }
	const document = {
		activeElement: null,
		documentElement: { lang: 'en', dataset: {}, style: { setProperty() {}, removeProperty() {} } },
		getElementById: (id) => nodes.get(id),
		querySelectorAll: () => Array.from(nodes.values()).filter((node) => node.dataset.i18n),
		createElement: (tag) => new Element(tag),
	}
	class Element {
		constructor(tagName) {
			this.tagName = tagName
			this.dataset = {}
			this.attributes = new Map()
			this.handlers = new Map()
			this.children = []
			this.style = { setProperty() {} }
		}
		append(...elements) { this.children.push(...elements) }
		replaceChildren(...children) { this.children = children }
		setAttribute(key, value) { this.attributes.set(key, value) }
		getAttribute(key) { return this.attributes.get(key) }
		addEventListener(type, handler) { this.handlers.set(type, handler) }
		fire(type, fields = {}) { return this.handlers.get(type)?.({ target: this, ...fields }) }
		focus() { document.activeElement = this }
		querySelectorAll(selector) {
			return this.children.flatMap((child) => [
				...(selector === 'button[data-start]' && child.tagName === 'button' && child.dataset.start ? [child] : []),
				...child.querySelectorAll(selector),
			])
		}
	}
	for (const match of html.matchAll(/<(\w+)[^>]* id="([^"]+)"([^>]*)>/g)) {
		const [, tag, id, attrs] = match
		const node = new Element(tag)
		node.hidden = /\bhidden\b/.test(attrs)
		node.dataset.i18n = attrs.match(/data-i18n="([^"]+)"/)?.[1]
		nodes.set(id, node)
	}
	nodes.get('mcp-translations').textContent = dictionary
	nodes.get('mcp-branding').textContent = JSON.stringify(fixture.branding)
	const window = {
		parent: host, addEventListener: (type, handler) => events.set(type, handler),
		removeEventListener: (type) => events.delete(type), setTimeout, clearTimeout,
		matchMedia: () => ({ matches: false }),
	}
	vm.runInNewContext(script, { window, document, getComputedStyle: () => ({ getPropertyValue: () => '#fff' }) })
	const deliver = (payload) => events.get('message')?.({ source: host, data: { jsonrpc: '2.0', ...payload } })
	const reply = (request, result) => deliver({ id: request.id, result })
	const notify = (method, params) => deliver({ method: 'ui/notifications/' + method, params })
	const init = sends.at(-1)
	assert.equal(init.method, 'ui/initialize')
	const hostCapabilities = {
		...(message ? { message: { text: {} } } : {}),
		...(serverTools ? { serverTools: {} } : {}),
	}
	reply(init, { protocolVersion: '2026-01-26', hostCapabilities, hostContext: { ...fixture.hostContext, locale } })
	await new Promise(setImmediate)
	assert.equal(sends.at(-1).method, 'ui/notifications/initialized')
	const node = (name) => nodes.get('mcp-availability-' + name)
	return {
		html, document, sends, reply, notify, fixture, node,
		slots: () => node('slots').children.flatMap((list) => list.children.map((item) => item.children[1])),
		open() {
			notify('tool-input', { arguments: fixture.arguments })
			notify('tool-result', fixture.result)
		},
	}
}

test('the availability grid uses the requested timezone, all four locales, and the nextcloud brand', { skip }, async () => {
	const view = await mount()
	view.open()
	assert.match(view.html, /connect-src 'none'; img-src data:/)
	assert.doesNotMatch(view.html, /\bfetch\s*\(|<(?:script|img)[^>]+src="https?:/i)
	assert.equal(view.document.getElementById('mcp-brand-name').textContent, 'Example Cloud')
	assert.equal(view.node('zone').textContent, 'America/Sao_Paulo (GMT-3)')
	assert.match(view.slots()[0].children[0].textContent, /^09:00/)
	assert.doesNotMatch(view.slots()[0].children[0].textContent, /GMT/)
	const labels = [
		['en', 'Availability', 'Free', 'Busy', 'Unknown', 'Previous period', 'Next period'],
		['pt-BR', 'Disponibilidade', 'Livre', 'Ocupado', 'Desconhecido', 'Período anterior', 'Período seguinte'],
		['es', 'Disponibilidad', 'Libre', 'Ocupado', 'Desconocido', 'Periodo anterior', 'Periodo siguiente'],
		['de', 'Verfügbarkeit', 'Frei', 'Gebucht', 'Unbekannt', 'Vorheriger Zeitraum', 'Nächster Zeitraum'],
	]
	for (const [locale, title, free, busy, unknown, previous, next] of labels) {
		view.notify('host-context-changed', { locale, theme: 'dark' })
		assert.equal(view.document.documentElement.lang, locale)
		assert.equal(view.document.documentElement.dataset.theme, 'dark')
		assert.equal(view.document.title, title)
		assert.deepEqual(view.slots().slice(0, 3).map((slot) => slot.children[1].textContent), [busy, free, unknown])
		assert.equal(view.node('previous').getAttribute('aria-label'), previous)
		assert.equal(view.node('next').getAttribute('aria-label'), next)
	}
})

test('the keyboard traverses free slots and selection sends just the time to the conversation', { skip }, async () => {
	const view = await mount()
	view.open()
	const [busy, first, unknown, second] = view.slots()
	assert.equal(busy.tagName, 'div')
	assert.equal(unknown.tagName, 'div')
	assert.equal(first.type, 'button')
	first.focus()
	let prevented = false
	view.node('slots').fire('keydown', { target: first, key: 'ArrowRight', preventDefault: () => { prevented = true } })
	assert.equal(prevented, true)
	assert.equal(view.document.activeElement, second)

	const sending = second.fire('click')
	const request = view.sends.at(-1)
	const { localStart: start, localEnd: end } = view.fixture.result.structuredContent.calendarAvailability.slots[3]
	assert.equal(request.method, 'ui/message')
	assert.deepEqual(request.params, {
		role: 'user', content: [{ type: 'text', text: `Selected time: ${start} to ${end} (America/Sao_Paulo).` }],
	})
	assert.match(start, /14:00:00-03:00$/)
	assert.equal(view.slots()[1].getAttribute('aria-disabled'), 'true')
	view.reply(request, {})
	await sending
	assert.equal(view.slots()[3].getAttribute('aria-pressed'), 'true')
	assert.equal(view.document.activeElement, view.slots()[3])
	assert.equal(view.node('feedback').textContent, 'Selected time sent to the chat.')
	assert.equal(view.sends.some((message) => message.method === 'tools/call'), false)
})

test('a host without message capability can receive the selected slot as model context', { skip }, async () => {
	const view = await mount({ message: false, serverTools: false })
	view.open()
	assert.equal(view.node('navigation').hidden, true)
	const sending = view.slots()[1].fire('click')
	const request = view.sends.at(-1)
	const { localStart: start, localEnd: end } = view.fixture.result.structuredContent.calendarAvailability.slots[1]
	assert.equal(request.method, 'ui/update-model-context')
	assert.deepEqual(request.params, { structuredContent: { selectedCalendarTime: { start, end, timezone: 'America/Sao_Paulo' } } })
	assert.match(start, /10:30:00-03:00$/)
	view.reply(request, { isError: true })
	await sending
	assert.equal(view.slots()[1].getAttribute('aria-pressed'), 'false')
	assert.equal(view.slots()[1].getAttribute('aria-disabled'), 'false')
	assert.match(view.node('feedback').textContent, /^Could not share/)
})

test('personal informational strips and the native warning are visible and accessible in four locales', { skip }, async () => {
	const view = await mount()
	const page = view.fixture.result.structuredContent.calendarAvailability
	const [busy, free, unknown] = page.slots
	const range = ({ start, end }) => ({ start, end })
	page.busy = [range(busy)]
	page.informative = [
		{ ...range(free), title: 'Weekly planning', calendar: 'Conference room', reason: 'not_participating' },
		{ ...range(unknown), title: 'Event without details', title_hidden: true, calendar: 'Team calendar', reason: 'declined' },
		{ ...range(busy), title: '', title_hidden: false, calendar: 'Personal', reason: 'declined' },
	]
	page.native_busy_conflicts = [range(free)]
	view.open()
	const locales = [
		['en', 'Informational events', 'You are not a participant.', 'You declined.', 'Event without details', 'Busy in Nextcloud', 'Nextcloud shows the indicated time as busy'],
		['pt-BR', 'Eventos informativos', 'Você não participa.', 'Você recusou.', 'Evento sem detalhes', 'Ocupado no Nextcloud', 'Para o Nextcloud, o horário indicado aparece ocupado'],
		['es', 'Eventos informativos', 'No participas.', 'Has rechazado la invitación.', 'Evento sin detalles', 'Ocupado en Nextcloud', 'Nextcloud muestra el horario indicado como ocupado'],
		['de', 'Informative Termine', 'Du nimmst nicht teil.', 'Du hast abgelehnt.', 'Termin ohne Details', 'In Nextcloud gebucht', 'Nextcloud zeigt diesen Zeitraum als gebucht'],
	]
	for (const [locale, heading, notAttending, declined, maskedTitle, busyLabel, warning] of locales) {
		view.notify('host-context-changed', { locale, theme: 'dark' })
		assert.equal(view.node('informative-label').textContent, heading)
		assert.equal(view.node('informative').hidden, false)
		assert.equal(view.node('native-warning').hidden, false)
		assert.ok(view.node('native-warning').textContent.includes(warning))
		const [booking, declinedEvent, emptyTitle] = view.node('informative-list').children.map((item) => item.children[1])
		assert.equal(booking.tagName, 'div')
		assert.equal(booking.dataset.status, 'informative')
		assert.equal(booking.children[0].textContent, 'Conference room · Weekly planning')
		assert.equal(booking.children[1].textContent, notAttending)
		assert.equal(declinedEvent.children[0].textContent, 'Team calendar · ' + maskedTitle)
		assert.equal(declinedEvent.children[1].textContent, declined)
		assert.equal(emptyTitle.children[0].textContent, 'Personal · ' + maskedTitle)
		const [, choose, unchecked] = view.slots()
		assert.ok(choose.getAttribute('aria-label').includes(busyLabel))
		assert.equal(choose.getAttribute('aria-describedby'), 'mcp-availability-native-warning')
		assert.equal(unchecked.tagName, 'div')
	}
	const choose = view.slots()[1]
	choose.focus()
	const sending = choose.fire('click')
	const request = view.sends.at(-1)
	assert.equal(request.method, 'ui/message')
	assert.ok(request.params.content[0].text.includes('Nextcloud zeigt diesen Zeitraum als gebucht'))
	view.reply(request, {})
	await sending
	assert.equal(view.document.activeElement, view.slots()[1])
})

test('the card omits personal details and offers no slot after an indeterminate personal read', { skip }, async () => {
	const view = await mount()
	const page = view.fixture.result.structuredContent.calendarAvailability
	page.slots = page.slots.map((slot) => ({ ...slot, status: 'unknown' }))
	view.open()
	assert.equal(view.node('informative').hidden, true)
	assert.equal(view.node('native-warning').hidden, true)
	assert.equal(view.slots().length, page.slots.length)
	assert.ok(view.slots().every((slot) => slot.tagName === 'div' && slot.dataset.status === 'unknown'))
})

test('a native conflict also survives selection through model context', { skip }, async () => {
	const view = await mount({ message: false })
	const page = view.fixture.result.structuredContent.calendarAvailability
	const { start, end } = page.slots[1]
	page.busy = []
	page.informative = []
	page.native_busy_conflicts = [{ start, end }]
	view.open()
	const sending = view.slots()[1].fire('click')
	const request = view.sends.at(-1)
	assert.equal(request.method, 'ui/update-model-context')
	assert.equal(request.params.structuredContent.selectedCalendarTime.nativeBusyConflict, true)
	view.reply(request, {})
	await sending
})

test('navigation reads the next range or page with the same attendees, and a cancellation discards late replies', { skip }, async () => {
	const view = await mount()
	view.open()
	const { arguments: original } = view.fixture
	const page = view.fixture.result.structuredContent.calendarAvailability
	const paging = view.node('more').fire('click')
	const first = view.sends.at(-1)
	assert.equal(first.method, 'tools/call')
	assert.deepEqual(first.params, { name: 'calendar_suggest_times', arguments: { ...original, next_index: 5 } })
	view.notify('tool-cancelled', { reason: 'cancelled' })
	assert.equal(view.node('feedback').textContent, unavailable)
	assert.equal(view.node('slots').getAttribute('aria-busy'), 'false')
	assert.equal(view.slots()[1].getAttribute('aria-disabled'), 'true')

	const navigating = view.node('next').fire('click')
	const next = view.sends.at(-1)
	const { start: from, end: to } = page.navigation.next
	assert.deepEqual(next.params, { name: 'calendar_suggest_times', arguments: { ...original, from, to } })
	view.reply(first, view.fixture.result)
	await paging
	assert.equal(view.node('feedback').textContent, 'Checking availability…')
	view.reply(next, { structuredContent: { calendarAvailability: { ...page, start: from, end: to, slots: [], nextIndex: null } } })
	await navigating
	assert.equal(view.node('feedback').textContent, 'No time slots were checked in this period.')
	assert.equal(view.node('more-actions').hidden, true)
})

test('an explicit check navigates with the check tool, and an initial cancellation stops its loader', { skip }, async () => {
	const cancelled = await mount()
	cancelled.notify('tool-cancelled', { reason: 'cancelled' })
	cancelled.open()
	assert.equal(cancelled.node('feedback').textContent, unavailable)
	assert.equal(cancelled.node('slots').getAttribute('aria-busy'), 'false')
	assert.deepEqual(cancelled.slots(), [])

	const view = await mount()
	const page = view.fixture.result.structuredContent.calendarAvailability
	const slot = page.slots[0]
	const args = { participants: ['team-member'], timezone: page.timezone, start: slot.start, end: slot.end }
	const move = (instant) => new Date(Date.parse(instant) - 86400000).toISOString().replace('.000Z', 'Z')
	const previous = { start: move(slot.start), end: move(slot.end) }
	view.notify('tool-input', { arguments: args })
	view.notify('tool-result', { structuredContent: { calendarAvailability: {
		...page, ...slot, mode: 'check', slots: [slot], navigation: { days: 1, previous }, nextIndex: null,
	} } })
	const reading = view.node('previous').fire('click')
	const request = view.sends.at(-1)
	assert.deepEqual(request.params, { name: 'calendar_check_availability', arguments: { ...args, ...previous } })
	view.reply(request, { isError: true })
	await reading
	assert.equal(view.node('feedback').textContent, unavailable)
	assert.equal(view.node('previous').getAttribute('aria-disabled'), 'false')
})


test('Today reads the server-provided range and unchecked gaps have no availability status', { skip }, async () => {
	const view = await mount()
	const page = view.fixture.result.structuredContent.calendarAvailability
	page.slots = page.slots.filter(({ status }) => status === 'free')
	page.navigation.today = page.navigation.previous
	view.open()
	assert.deepEqual(view.slots().map((slot) => slot.dataset.status), ['free', 'free', 'free'])
	assert.equal(view.node('key-busy').hidden, true)
	const pending = view.node('today').fire('click')
	const request = view.sends.at(-1)
	assert.equal(request.params.name, 'calendar_suggest_times')
	assert.equal(request.params.arguments.from, page.navigation.today.start)
	assert.equal(request.params.arguments.to, page.navigation.today.end)
	view.reply(request, { isError: true })
	await pending
})

test('each time in a multi-day timeline includes its local date for screen readers', { skip }, async () => {
	const view = await mount()
	const page = view.fixture.result.structuredContent.calendarAvailability
	const [busy, free, unknown] = page.slots
	const nextDay = (iso) => {
		const date = new Date(iso.slice(0, 10) + 'T00:00:00Z')
		date.setUTCDate(date.getUTCDate() + 1)
		return date.toISOString().slice(0, 10) + iso.slice(10)
	}
	const shift = (slot) => ({
		...slot, start: nextDay(slot.start), end: nextDay(slot.end),
		localStart: nextDay(slot.localStart), localEnd: nextDay(slot.localEnd),
	})
	const tomorrowFree = shift(free)
	const tomorrowUnknown = shift(unknown)
	page.slots = [busy, free, tomorrowFree, tomorrowUnknown]
	page.end = nextDay(page.end)
	view.open()

	const date = new Intl.DateTimeFormat('en', {
		timeZone: page.timezone, weekday: 'short', month: 'short', day: 'numeric', year: 'numeric',
	})
	const dateFor = (slot) => date.format(Date.parse(slot.start))
	const [busyRow, freeButton, tomorrowButton, unknownRow] = view.slots()
	assert.equal(freeButton.getAttribute('aria-label'), `${dateFor(free)}, 10:30 – 11:00, Free`)
	assert.equal(tomorrowButton.getAttribute('aria-label'), `${dateFor(tomorrowFree)}, 10:30 – 11:00, Free`)
	for (const [row, slot] of [[busyRow, busy], [unknownRow, tomorrowUnknown]]) {
		const day = row.children[0]
		assert.equal(day.className, 'mcp-visually-hidden')
		assert.equal(day.getAttribute('aria-hidden'), undefined)
		assert.equal(day.textContent, dateFor(slot) + ', ')
	}
})
