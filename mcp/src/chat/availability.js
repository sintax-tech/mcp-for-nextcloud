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
	const personal = createPersonalAvailabilityView({
		section: node('informative'), list: node('informative-list'), warning: node('native-warning'), isRange,
	})
	const navigation = node('navigation')
	const previous = node('previous')
	const today = node('today')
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
			|| !personal.validate(candidate) || !Array.isArray(candidate.slots) || candidate.slots.length > 32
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
		const clock = new Intl.DateTimeFormat(locale, { timeZone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
		const secondsClock = new Intl.DateTimeFormat(locale, { timeZone, hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' })
		function formatRange(range, includeDay = false) {
			const start = Date.parse(range.start)
			const end = Date.parse(range.end)
			const day = date.format(start)
			const endsOn = date.format(end)
			const format = range.start.slice(17, 19) === '00' && range.end.slice(17, 19) === '00' ? clock : secondsClock
			const endTime = format.format(end)
			return (includeDay && startDay !== endDay ? day + ', ' : '') + format.format(start) + ' – '
				+ (day === endsOn ? endTime : endsOn + ', ' + endTime)
		}
		const startDay = date.format(Date.parse(page.start))
		const endDay = date.format(Date.parse(page.end) - 1)
		personal.render(page, formatRange, translate)
		node('dates').textContent = startDay === endDay ? startDay : startDay + ' – ' + endDay
		const zoneOffset = new Intl.DateTimeFormat(locale, { timeZone, timeZoneName: 'shortOffset' })
		const offsetAt = (instant) => zoneOffset.formatToParts(instant).find((part) => part.type === 'timeZoneName')?.value
		const offsets = [...new Set([offsetAt(Date.parse(page.start)), offsetAt(Date.parse(page.end) - 1)])].filter(Boolean)
		node('zone').textContent = offsets.length > 0 ? timeZone + ' (' + offsets.join(' / ') + ')' : timeZone
		node('audience').textContent = page.actorIncluded ? '' : translate('Your calendar was not included.')
		const [previousLabel, nextLabel] = navigationLabels.get(page.navigation?.days) ?? ['Previous period', 'Next period']
		previous.setAttribute('aria-label', translate(previousLabel))
		next.setAttribute('aria-label', translate(nextLabel))
		enable(previous, canBrowse && !reading && !sending && isRange(page.navigation?.previous))
		enable(today, canBrowse && !reading && !sending && isRange(page.navigation?.today) && page.navigation.today.start !== page.start)
		enable(next, canBrowse && !reading && !sending && isRange(page.navigation?.next))
		enable(more, !node('more-actions').hidden && !reading && !sending)

		const focused = document.activeElement?.dataset?.start
		const canChoose = !!capabilities && !reading && !sending && notice !== 'Could not check availability.'
		const list = document.createElement('ol')
		list.className = 'mcp-timeline'
		list.setAttribute('role', 'list')
		rows.replaceChildren(list)
		const hasFree = page.slots.some(({ status }) => status === 'free')
		const hasBusy = page.slots.some(({ status }) => status === 'busy')
		node('legend').hidden = !hasFree && !hasBusy
		node('key-free').hidden = !hasFree
		node('key-busy').hidden = !hasBusy
		const slots = page.slots.slice().sort((left, right) => Date.parse(left.start) - Date.parse(right.start))
		let coveredThrough = Date.parse(page.start)
		let previousDay
		for (const slot of slots) {
			const start = Date.parse(slot.start)
			const end = Date.parse(slot.end)
			const day = date.format(start)
			const time = formatRange(slot)
			const tick = startDay !== endDay && previousDay !== day ? day + ' · ' + clock.format(start) : clock.format(start)
			const gap = Math.max(0, start - coveredThrough)
			const span = end - start
			const accessibleDay = startDay === endDay ? '' : day
			renderSlot(list, slot, { time, accessibleDay, tick, gap, span, canChoose, focused })
			previousDay = day
			coveredThrough = Math.max(coveredThrough, end)
		}
	}

	function renderSlot(list, slot, { time, accessibleDay, tick, gap, span, canChoose, focused }) {
		const item = document.createElement('li')
		const position = document.createElement('span')
		position.className = 'mcp-tick'
		position.setAttribute('aria-hidden', 'true')
		position.textContent = tick
		const selectable = slot.status === 'free'
		const control = document.createElement(selectable ? 'button' : 'div')
		const chosen = selected === slot.start
		control.className = 'mcp-slot'
		control.dataset.status = slot.status
		control.style.setProperty('--mcp-slot-height', Math.min(180, Math.max(34, span / 3600000 * 34)) + 'px')
		if (gap > 0) item.style.setProperty('--mcp-gap-height', Math.min(34, gap / 3600000 * 12) + 'px')
		const label = document.createElement('span')
		label.textContent = time
		if (!selectable && accessibleDay) {
			const day = document.createElement('span')
			day.className = 'mcp-visually-hidden'
			day.textContent = accessibleDay + ', '
			control.append(day)
		}
		const status = document.createElement('span')
		const conflict = selectable && personal.conflicts(page, slot)
		const nativeStatus = conflict ? ' · ' + translate('Busy in Nextcloud') : ''
		const statusText = translate(statusLabels[slot.status]) + nativeStatus
		status.textContent = chosen ? translate('Selected') + nativeStatus : statusText
		control.append(label, status)
		item.append(position, control)
		list.append(item)
		if (!selectable) return
		control.type = 'button'
		control.dataset.start = slot.start
		control.setAttribute('aria-label', [accessibleDay, time, statusText].filter(Boolean).join(', '))
		if (conflict) control.setAttribute('aria-describedby', 'mcp-availability-native-warning')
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
			const conflict = personal.conflicts(page, slot)
			if (capabilities.message?.text) {
				const text = translate('Selected time: {start} to {end} ({timezone}).')
					.replace(/\{(start|end|timezone)\}/g, (_, field) => ({ start, end, timezone })[field])
				const response = await bridge.sendMessage([{ type: 'text', text: text + (conflict ? ' ' + translate(personal.warningText) : '') }])
				if (response?.isError) throw new Error('Message was rejected')
				notice = 'Selected time sent to the chat.'
			} else {
				const selectedCalendarTime = { start, end, timezone }
				if (conflict) selectedCalendarTime.nativeBusyConflict = true
				const response = await bridge.updateModelContext({ structuredContent: { selectedCalendarTime } })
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

	for (const [button, direction] of [[previous, 'previous'], [today, 'today'], [next, 'next'], [more, 'more']]) {
		button.addEventListener('click', () => {
			if (button.getAttribute('aria-disabled') !== 'false') return
			return direction === 'more' ? browse(page, page.nextIndex) : browse(page.navigation[direction])
		})
	}
	rows.addEventListener('keydown', (event) => {
		if (!event.target.dataset?.start || !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) return
		const slots = Array.from(rows.querySelectorAll('button[data-start]'))
		const current = slots.indexOf(event.target)
		if (current === -1) return
		event.preventDefault()
		slots[current + (['ArrowLeft', 'ArrowUp'].includes(event.key) ? -1 : 1)]?.focus()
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
