/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

/**
 * Generic host data for the installed availability iframe.
 * The capture harness can supply a reference instant to reproduce the same calendar dates.
 */
function agendaFixture(reference = new Date()) {
	const noon = new Date(reference)
	noon.setUTCHours(12, 0, 0, 0)
	noon.setUTCDate(noon.getUTCDate() + 7)
	const instant = (minutes) => new Date(noon.getTime() + minutes * 60000).toISOString().replace('.000Z', 'Z')
	const periodMinutes = 8 * 60
	const range = (minutes) => ({ start: instant(minutes), end: instant(minutes + periodMinutes) })
	const timezone = 'America/Sao_Paulo'
	const local = (minutes) => instant(minutes - 180).replace('Z', '-03:00')
	const slots = [[0, 'busy'], [90, 'free'], [180, 'unknown'], [300, 'free'], [390, 'free']].map(
		([minutes, status]) => ({ start: instant(minutes), end: instant(minutes + 30),
			localStart: local(minutes), localEnd: local(minutes + 30), status }),
	)
	const window = range(0)
	return {
		branding: { name: 'Example Cloud', accent: '#1669a8', logo: null },
		hostContext: { locale: 'pt-BR', theme: 'light' },
		arguments: {
			participants: ['team-member'], from: window.start, to: window.end, timezone,
			duration_minutes: 30, step_minutes: 30, working_hours: { weekdays: [1, 2, 3, 4, 5, 6, 7], start: '09:00', end: '17:00' },
		},
		result: {
			structuredContent: { calendarAvailability: {
				mode: 'suggest', ...window, timezone, actorIncluded: true, slots, nextIndex: 5,
				navigation: { days: null, previous: range(-periodMinutes), next: range(periodMinutes) },
			} },
		},
	}
}

module.exports = { agendaFixture }
