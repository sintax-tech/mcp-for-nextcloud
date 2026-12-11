/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

/** Informational events and native differences of the authenticated user's availability. */
function createPersonalAvailabilityView({ section, list, warning, isRange }) {
	const reasons = {
		shared_calendar: 'You are not a participant.',
		not_participating: 'You are not a participant.',
		declined: 'You declined.',
	}
	const warningText = 'Nextcloud shows the indicated time as busy to people who invite you.'

	function validate(page) {
		const fields = [page.busy, page.informative, page.native_busy_conflicts]
		if (fields.every((value) => value === undefined)) return true
		if (page.actorIncluded !== true || !fields.every(Array.isArray)) return false
		const within = (range) => isRange(range) && range.start >= page.start && range.end <= page.end
		return page.busy.every(within) && page.native_busy_conflicts.every(within)
			&& page.informative.every((item) => within(item) && typeof item.title === 'string'
				&& typeof item.calendar === 'string' && Object.hasOwn(reasons, item.reason))
	}

	function conflicts(page, slot) {
		return (page.native_busy_conflicts ?? []).some((range) => range.start < slot.end && slot.start < range.end)
	}

	function render(page, formatRange, translate) {
		const events = page.informative ?? []
		section.hidden = events.length === 0
		list.replaceChildren()
		for (const event of events) {
			const item = document.createElement('li')
			const time = document.createElement('span')
			time.className = 'mcp-tick'
			time.textContent = formatRange(event, true)
			const detail = document.createElement('div')
			detail.className = 'mcp-slot'
			detail.dataset.status = 'informative'
			const title = document.createElement('span')
			const eventTitle = event.title_hidden || event.title === '' ? translate('Event without details') : event.title
			title.textContent = event.calendar + ' · ' + eventTitle
			const reason = document.createElement('span')
			reason.className = 'mcp-informative-detail mcp-muted'
			reason.textContent = translate(reasons[event.reason])
			detail.append(title, reason)
			item.append(time, detail)
			list.append(item)
		}
		const ranges = page.native_busy_conflicts ?? []
		warning.hidden = ranges.length === 0
		warning.textContent = ranges.length === 0 ? '' : translate(warningText) + ' '
			+ ranges.map((range) => formatRange(range, true)).join(' · ')
	}

	return { validate, render, conflicts, warningText }
}
