/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Format date-only and floating values as civil time, and convert only instants. */
function createMcpTaskDates(locale, timeZone, today, translate) {
	const clockOptions = { hour: '2-digit', minute: '2-digit' }
	const clock = new Intl.DateTimeFormat(locale, { ...clockOptions, timeZone })
	const wallClock = new Intl.DateTimeFormat(locale, { ...clockOptions, timeZone: 'UTC' })
	const shortDate = { timeZone: 'UTC', month: '2-digit', day: '2-digit' }
	const date = new Intl.DateTimeFormat(locale, shortDate)
	const dateWithYear = new Intl.DateTimeFormat(locale, { ...shortDate, year: 'numeric' })
	const fullDate = new Intl.DateTimeFormat(locale, { timeZone: 'UTC', dateStyle: 'long' })
	const dayKey = new Intl.DateTimeFormat('en-CA', { ...shortDate, timeZone, year: 'numeric', calendar: 'iso8601' })

	return {
		/** Return the YYYY-MM-DD day used to place the admitted row in its group. */
		day(item) {
			if (typeof item.due !== 'string') return ''
			if (/^\d{4}-\d{2}-\d{2}$/.test(item.due)) return item.due
			const instant = new Date(item.due)
			if (Number.isNaN(+instant)) return ''
			if (item.dueFloating) return item.due.slice(0, 10)
			const parts = Object.fromEntries(dayKey.formatToParts(instant).map(({ type, value }) => [type, value]))
			return [parts.year.padStart(4, '0'), parts.month, parts.day].join('-')
		},
		/** Return the relative display, absolute date, and accessible label with the same due status. */
		due(item, day, closed) {
			const civil = new Date(day + 'T00:00:00Z')
			const value = item.dueFloating ? item.due.slice(0, 19) : item.due
			const time = value === day ? '' : item.dueFloating
				? wallClock.format(new Date(value + 'Z')) : clock.format(new Date(value))
			const short = (day.slice(0, 4) === today.slice(0, 4) ? date : dateWithYear).format(civil)
			const absolute = fullDate.format(civil) + (time ? ', ' + time : '')
			const overdue = day < today && !closed
			let label = short + (time ? ' · ' + time : '')
			let accessible = absolute
			if (overdue) {
				const pattern = translate('Overdue: %s')
				label = pattern.replace('%s', short)
				accessible = pattern.replace('%s', absolute)
			} else if (day === today) {
				const todayLabel = translate('Today')
				label = time ? translate('Today at %s').replace('%s', time) : todayLabel.toLocaleLowerCase(locale)
				accessible = todayLabel + ', ' + absolute
			}
			return { label, absolute, accessible, overdue, value }
		},
	}
}
