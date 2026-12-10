/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
;(function () {
	'use strict'

	const tools = { check: 'calendar_check_availability', suggest: 'calendar_suggest_times' }
	const statusLabels = { free: 'Free', busy: 'Busy', unknown: 'Unknown' }
	const navigationLabels = new Map([
		[1, ['Previous day', 'Next day']],
		[7, ['Previous week', 'Next week']],
	])
	const dictionary = JSON.parse(document.getElementById('mcp-translations').textContent)
	const branding = JSON.parse(document.getElementById('mcp-branding').textContent)
	const node = (name) => document.getElementById('mcp-availability-' + name)
	const period = node('period')
	const rows = node('slots')
	const navigation = node('navigation')
	const previous = node('previous')
	const next = node('next')
	const more = node('more')
	const feedback = node('feedback')

	let translate = (text) => text
	let capabilities
	let input
	let page
	let displayZone
	let selected
	let reading
	let sending = false
	let initialPending = true
	let notice = 'Checking availability…'

	function isUtc(instant) {
		return typeof instant === 'string' && /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(instant) && Number.isFinite(Date.parse(instant))
	}

	function isRange(range) {
		return isUtc(range?.start) && isUtc(range.end) && range.start < range.end
	}

	function isLocal(instant) {
		return typeof instant === 'string' && /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/.test(instant)
			&& Number.isFinite(Date.parse(instant))
	}

	function showResult(result) {
		const candidate = result?.structuredContent?.calendarAvailability
		if (result?.isError || !isRange(candidate) || !Object.hasOwn(tools, candidate.mode) || typeof candidate.timezone !== 'string'
			|| !Array.isArray(candidate.slots) || candidate.slots.length > 32
			|| !candidate.slots.every((slot) => isRange(slot) && isLocal(slot.localStart) && isLocal(slot.localEnd)
				&& Object.hasOwn(statusLabels, slot.status)
				&& slot.start >= candidate.start && slot.end <= candidate.end)) {
			notice = 'Could not check availability.'
			return
		}
		try {
			new Intl.DateTimeFormat('en', { timeZone: candidate.timezone })
			displayZone = candidate.timezone
		} catch {
			// A browser's timezone database may lack an IANA name accepted by PHP.
			displayZone = 'UTC'
		}
		page = candidate
		selected = undefined
		notice = page.slots.length ? '' : 'No time slots were checked in this period.'
	}

	function enable(button, allowed) {
		button.setAttribute('aria-disabled', String(!allowed))
	}

	function render() {
		feedback.textContent = notice ? translate(notice) : ''
		period.hidden = !page
		const canBrowse = !!page && !!capabilities?.serverTools && Array.isArray(input?.participants)
		navigation.hidden = !canBrowse
		node('more-actions').hidden = !canBrowse || page.mode !== 'suggest' || !Number.isInteger(page.nextIndex)
		rows.setAttribute('aria-busy', String(initialPending || !!reading))
		if (!page) return

		const locale = document.documentElement.lang
		const timeZone = displayZone
		const date = new Intl.DateTimeFormat(locale, { timeZone, weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })
		const clock = new Intl.DateTimeFormat(locale, { timeZone, hour: 'numeric', minute: '2-digit', timeZoneName: 'shortOffset' })
		const secondsClock = new Intl.DateTimeFormat(locale, { timeZone, hour: 'numeric', minute: '2-digit', second: '2-digit', timeZoneName: 'shortOffset' })
		const startDay = date.format(Date.parse(page.start))
		const endDay = date.format(Date.parse(page.end) - 1)
		node('dates').textContent = startDay === endDay ? startDay : startDay + ' – ' + endDay
		node('zone').textContent = timeZone
		node('audience').textContent = page.actorIncluded ? '' : translate('Your calendar was not included.')
		const [previousLabel, nextLabel] = navigationLabels.get(page.navigation?.days) ?? ['Previous period', 'Next period']
		previous.textContent = translate(previousLabel)
		next.textContent = translate(nextLabel)
		enable(previous, canBrowse && !reading && !sending && isRange(page.navigation?.previous))
		enable(next, canBrowse && !reading && !sending && isRange(page.navigation?.next))
		enable(more, !node('more-actions').hidden && !reading && !sending)

		const focused = document.activeElement?.dataset?.start
		const canChoose = !!capabilities && !reading && !sending && notice !== 'Could not check availability.'
		rows.replaceChildren()
		const days = new Map()
		for (const slot of page.slots) {
			const day = date.format(Date.parse(slot.start))
			if (!days.has(day)) {
				const group = document.createElement('section')
				const list = document.createElement('ul')
				group.className = 'mcp-day'
				if (startDay !== endDay) {
					const heading = document.createElement('h2')
					heading.textContent = day
					group.append(heading)
				}
				list.className = 'mcp-slots'
				list.setAttribute('role', 'list')
				group.append(list)
				rows.append(group)
				days.set(day, list)
			}
			const list = days.get(day)
			const format = slot.start.slice(17, 19) === '00' && slot.end.slice(17, 19) === '00' ? clock : secondsClock
			const endsOn = date.format(Date.parse(slot.end))
			const endTime = format.format(Date.parse(slot.end))
			const time = format.format(Date.parse(slot.start)) + ' – ' + (day === endsOn ? endTime : endsOn + ', ' + endTime)
			renderSlot(list, slot, time, canChoose, focused)
		}
	}

	function renderSlot(list, slot, time, canChoose, focused) {
		const item = document.createElement('li')
		const selectable = slot.status === 'free'
		const control = document.createElement(selectable ? 'button' : 'div')
		const chosen = selected === slot.start
		control.className = 'mcp-slot'
		control.dataset.status = slot.status
		const label = document.createElement('span')
		label.textContent = time
		const status = document.createElement('span')
		status.textContent = translate(chosen ? 'Selected' : statusLabels[slot.status])
		control.append(label, status)
		item.append(control)
		list.append(item)
		if (!selectable) return
		control.type = 'button'
		control.dataset.start = slot.start
		control.setAttribute('aria-label', time + ', ' + translate('Free'))
		control.setAttribute('aria-pressed', String(chosen))
		enable(control, canChoose && !chosen)
		control.addEventListener('click', () => {
			if (control.getAttribute('aria-disabled') !== 'true') return select(slot)
		})
		if (focused === slot.start) control.focus({ preventScroll: true })
	}

	async function select(slot) {
		sending = true
		notice = 'Sending the selected time…'
		render()
		try {
			const { localStart: start, localEnd: end } = slot
			const timezone = page.timezone
			if (capabilities.message?.text) {
				const text = translate('Selected time: {start} to {end} ({timezone}).')
					.replace(/\{(start|end|timezone)\}/g, (_, field) => ({ start, end, timezone })[field])
				const response = await bridge.sendMessage([{ type: 'text', text }])
				if (response?.isError) throw new Error('Message was rejected')
				notice = 'Selected time sent to the chat.'
			} else {
				const response = await bridge.updateModelContext({ structuredContent: { selectedCalendarTime: { start, end, timezone } } })
				if (response?.isError) throw new Error('Context was rejected')
				notice = 'The chat can use this time in your next message.'
			}
			selected = slot.start
		} catch {
			notice = 'Could not share the selected time with the chat.'
		} finally {
			sending = false
			render()
		}
	}

	async function browse(range, nextIndex) {
		const { participants } = input
		const { mode, timezone } = page
		const { start, end } = range
		const argumentsForRead = { participants, timezone }
		if (mode === 'check') {
			Object.assign(argumentsForRead, { start, end })
		} else {
			const { duration_minutes, step_minutes, working_hours } = input
			Object.assign(argumentsForRead, { duration_minutes, step_minutes, working_hours, from: start, to: end })
			if (nextIndex !== undefined) argumentsForRead.next_index = nextIndex
		}
		const request = bridge.callTool(tools[mode], argumentsForRead)
		reading = request
		notice = 'Checking availability…'
		render()
		try {
			const result = await request
			if (reading === request) showResult(result)
		} catch {
			if (reading === request) notice = 'Could not check availability.'
		} finally {
			if (reading === request) {
				reading = undefined
				render()
			}
		}
	}

	const bridge = createMcpAppBridge({
		name: 'MCP for Cloud calendar availability',
		version: '1',
		tools: Object.values(tools),
		onContext(context) {
			translate = applyMcpAppContext(context, dictionary)
			applyMcpBranding(branding)
			render()
		},
		onInput(argumentsFromHost) {
			input = argumentsFromHost
			render()
		},
		onResult(result) {
			if (!initialPending) return
			initialPending = false
			showResult(result)
			render()
		},
		onCancel() {
			if (!initialPending && !reading) return
			initialPending = false
			reading = undefined
			notice = 'Could not check availability.'
			render()
		},
	})

	for (const [button, direction] of [[previous, 'previous'], [next, 'next'], [more, 'more']]) {
		button.addEventListener('click', () => {
			if (button.getAttribute('aria-disabled') !== 'false') return
			return direction === 'more' ? browse(page, page.nextIndex) : browse(page.navigation[direction])
		})
	}
	rows.addEventListener('keydown', (event) => {
		if (!event.target.dataset?.start || !['ArrowLeft', 'ArrowRight'].includes(event.key)) return
		const slots = Array.from(rows.querySelectorAll('button[data-start]'))
		const current = slots.indexOf(event.target)
		if (current === -1) return
		event.preventDefault()
		slots[current + (event.key === 'ArrowLeft' ? -1 : 1)]?.focus()
	})

	applyMcpBranding(branding)
	bridge.connect().then((hostCapabilities) => {
		capabilities = hostCapabilities ?? {}
		render()
	}).catch(() => {
		initialPending = false
		notice = 'Could not check availability.'
		render()
	})
})()
