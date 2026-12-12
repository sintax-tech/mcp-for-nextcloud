/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const calendar = '/remote.php/dav/calendars/alex/personal/'
const tasks = [
	{ uid: 'report', summary: 'Send monthly report', due: '2026-12-10', priority: 1 },
	{ uid: 'review', summary: 'Review the supplier contract', due: '2026-12-12T20:00:00Z', priority: 5 },
	{ uid: 'call', summary: 'Call the example client', due: '2026-12-13T00:30:00Z', priority: 0 },
	{ uid: 'slides', summary: 'Prepare Q1 presentation', due: '2026-12-16', priority: 9 },
	{ uid: 'research', summary: 'Collect references', due: null, priority: 0 },
].map((task) => ({ status: 'NEEDS-ACTION', recurring: false, ...task }))

function taskResult(items = tasks, options = {}) {
	const { mode = 'list', listName = 'Personal', offset = 0, limit = 5, nextOffset = null,
		includeCompleted = false, category, parent, timeZone = 'America/Sao_Paulo' } = options
	return {
		content: [{ type: 'text', text: 'Task result' }],
		structuredContent: {
			tasksView: {
				mode, timeZone, today: '2026-12-12', list: { path: calendar, name: listName }, items,
				...(mode === 'list' ? {
					page: { limit, offset, hasMore: nextOffset !== null, nextOffset },
					filters: { includeCompleted, ...(category ? { category } : {}), ...(parent ? { parent } : {}) },
				} : {}),
			},
		},
	}
}

module.exports = { calendar, tasks, taskResult }
