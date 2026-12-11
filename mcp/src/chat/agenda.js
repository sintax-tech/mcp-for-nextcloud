/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

(() => {
	const byId = (id) => document.getElementById(id)
	const dictionary = JSON.parse(byId('mcp-translations').textContent)
	const branding = JSON.parse(byId('mcp-branding').textContent)
	const days = byId('agenda-days')
	const dayMillis = 86_400_000
	let translate = (key) => key
	let capabilities
	let data = null
	let formatters
	const actions = createMcpReadActions(render)
	const bridge = createMcpAppBridge({
		name: 'Nextcloud Agenda',
		version: '1.7.1',
		tools: ['calendar_list_events'],
		onContext(context) {
			translate = applyMcpAppContext(context, dictionary)
			applyMcpBranding(branding)
			render()
		},
		onResult(result) {
			actions.reset()
			try {
				data = agendaResult(result)
			} catch {
				data = null
				actions.reset('Could not complete this action.')
			}
			render()
		},
		onCancel() {
			actions.reset('Cancelled')
			render()
		},
	})

	function agendaResult(result) {
		const agenda = mcpReadObject(result, 'agenda')
		if (!Array.isArray(agenda.events) || !Number.isFinite(Date.parse(agenda.from)) || !Number.isFinite(Date.parse(agenda.to))) {
			throw new Error('Invalid event listing')
		}
		return agenda
	}

	function render(focus = document.activeElement?.id) {
		byId('agenda-header').hidden = data === null
		byId('agenda-navigation').hidden = !capabilities?.serverTools || !data?.navigation
		byId('agenda-status').textContent = actions.status ? translate(actions.status) : ''
		days.setAttribute('aria-busy', String(actions.busy))
		if (data === null) {
			days.replaceChildren()
			return
		}

		const locale = document.documentElement.lang
		let zone = data.timeZone
		try { new Intl.DateTimeFormat(locale, { timeZone: zone }) } catch { zone = 'UTC' }
		formatters = {
			dayKey: new Intl.DateTimeFormat('en', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' }),
			time: new Intl.DateTimeFormat(locale, { timeZone: zone, hour: '2-digit', minute: '2-digit' }),
			day: new Intl.DateTimeFormat(locale, { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' }),
			range: new Intl.DateTimeFormat(locale, { timeZone: 'UTC', day: 'numeric', month: 'long', year: 'numeric' }),
		}

		const from = Date.parse(data.from)
		const to = Date.parse(data.to)
		const first = localDay(new Date(from))
		const last = localDay(new Date(Math.max(from, to - 1)))
		const firstDay = civilDate(first)
		const lastDay = civilDate(last)
		byId('agenda-period').textContent = formatters.range.formatRange(firstDay, lastDay)
		byId('agenda-zone').textContent = zone
		for (const id of ['day', 'week']) byId('agenda-' + id).setAttribute('aria-pressed', String(data.mode === id))
		for (const id of ['day', 'week', 'previous', 'next']) byId('agenda-' + id).setAttribute('aria-disabled', String(actions.busy))
		const grouped = new Map()
		if (lastDay - firstDay <= 7 * dayMillis) {
			for (let epoch = +firstDay; epoch <= +lastDay; epoch += dayMillis) {
				grouped.set(new Date(epoch).toISOString().slice(0, 10), [])
			}
		}
		for (const [index, event] of data.events.entries()) {
			const civil = event.allDay ? event.start : localDay(new Date(event.start))
			const day = civil < first ? first : civil
			if (!grouped.has(day)) grouped.set(day, [])
			grouped.get(day).push({ event, index })
		}
		days.replaceChildren(...[...grouped].sort(([a], [b]) => a.localeCompare(b)).map(([day, rows]) => dayGroup(day, rows)))
		if (grouped.size === 0) days.append(mcpReadNode('p', translate('No events'), 'mcp-muted'))
		if (data.truncated) days.append(mcpReadNode('p', translate('Some events are not shown. Choose a shorter period.'), 'mcp-muted'))
		if (focus) byId(focus)?.focus({ preventScroll: true })
	}

	function civilDate(day) {
		return new Date(day + 'T00:00:00Z')
	}

	function localDay(date) {
		const parts = Object.fromEntries(formatters.dayKey.formatToParts(date).map(({ type, value }) => [type, value]))
		return [parts.year.padStart(4, '0'), parts.month, parts.day].join('-')
	}

	function eventTime(event) {
		if (event.allDay) return translate('All day')
		const start = new Date(event.start)
		const end = new Date(event.end)
		const clock = formatters.time.formatRange(start, end)
		if (localDay(start) === localDay(end)) return clock
		return formatters.day.format(civilDate(localDay(start))) + ' ' + formatters.time.format(start) + ' – '
			+ formatters.day.format(civilDate(localDay(end))) + ' ' + formatters.time.format(end)
	}

	function dayGroup(day, rows) {
		const section = mcpReadNode('section', '', 'agenda-day')
		const label = mcpReadNode('h3', formatters.day.format(civilDate(day)))
		label.id = 'agenda-date-' + day
		section.setAttribute('aria-labelledby', label.id)
		section.append(label)
		if (rows.length === 0) {
			section.append(mcpReadNode('p', translate('No events'), 'mcp-muted'))
			return section
		}
		const list = document.createElement('ul')
		for (const { event, index } of rows.sort((a, b) => Number(b.event.allDay) - Number(a.event.allDay)
			|| Date.parse(a.event.start) - Date.parse(b.event.start))) {
			const item = document.createElement('li')
			item.append(eventRow(event, index, label.textContent))
			list.append(item)
		}
		section.append(list)
		return section
	}

	function eventRow(event, index, dateLabel) {
		const interactive = event.redacted === false && typeof event.uid === 'string' && event.uid !== ''
		const row = mcpReadNode(interactive ? 'button' : 'div', '', 'agenda-event')
		const free = event.availability === 'free' && !event.redacted
		row.dataset.muted = String(free || event.informative === true)
		const color = mcpReadColor(event.color)
		if (color) row.style.setProperty('--agenda-color', color)
		const time = eventTime(event)
		const title = event.redacted ? translate('Event without details') : event.summary
		const heading = mcpReadNode('span', title, 'agenda-title')
		const accessible = [dateLabel, time, title]
		if (free || event.informative) {
			const state = translate(free ? 'Free' : 'Informational')
			heading.append(mcpReadNode('span', state, 'agenda-chip'))
			accessible.push(state)
		}
		if (event.participates && !event.redacted) {
			const participation = translate('You participate')
			heading.append(mcpReadNode('span', participation, 'agenda-chip'))
			accessible.push(participation)
		}
		row.append(mcpReadNode('span', time, 'agenda-time'), heading, mcpReadNode('span', event.calendarName, 'agenda-calendar'))
		if (interactive) {
			row.type = 'button'
			row.id = 'agenda-event-' + index
			row.setAttribute('aria-label', [...accessible, event.calendarName].filter(Boolean).join(', '))
			row.setAttribute('aria-disabled', String(actions.busy))
			row.addEventListener('click', () => selectEvent(event, row.id))
		}
		return row
	}

	function selectEvent(event, focus) {
		const startDay = event.allDay ? event.start : localDay(new Date(event.start))
		const zone = event.allDay ? '' : ' (' + formatters.time.resolvedOptions().timeZone + ')'
		const date = formatters.range.format(civilDate(startDay)) + ', ' + eventTime(event) + zone
		const fields = { title: event.summary, date, calendar: event.calendarName }
		const text = translate('I chose the event “{title}” on {date} in {calendar}.')
			.replace(/\{(\w+)\}/g, (token, key) => fields[key] ?? token)
		actions.run((current) => shareMcpReadChoice(bridge, capabilities?.message?.text, current, text, {
			selected_event: {
				uid: event.uid, calendar: event.calendar, summary: event.summary, start: event.start, end: event.end,
				...(event.recurrenceId ? { recurrenceId: event.recurrenceId } : {}),
			},
		}), focus)
	}

	function navigate(mode, action, focus) {
		if (!capabilities?.serverTools) return
		const range = data?.navigation?.[mode]?.[action]
		if (!range) return
		const args = { ...range, ...(data.calendar ? { calendar: data.calendar } : {}) }
		actions.run(async (current) => {
			const response = agendaResult(await bridge.callTool('calendar_list_events', args))
			if (current()) data = response
		}, focus)
	}

	for (const mode of ['day', 'week']) {
		const id = 'agenda-' + mode
		byId(id).addEventListener('click', () => navigate(mode, 'current', id))
	}
	for (const direction of ['previous', 'next']) {
		const id = 'agenda-' + direction
		byId(id).addEventListener('click', () => navigate(data?.mode, direction, id))
	}
	bridge.connect().then((host) => {
		capabilities = host
		render()
	}).catch(() => {
		actions.reset('Could not complete this action.')
		render()
	})
})()
