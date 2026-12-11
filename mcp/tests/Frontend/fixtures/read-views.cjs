/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const boards = [
	{ id: 7, title: 'Studio projects', color: '32975a' },
	{ id: 8, title: 'Operations', color: '3578c5' },
]
const stacks = [
	{ id: 71, boardId: 7, title: 'To do', cardsCount: 3 },
	{ id: 72, boardId: 7, title: 'In progress', cardsCount: 2 },
	{ id: 73, boardId: 7, title: 'Completed', cardsCount: 1 },
]
const names = [{ uid: 'alex', displayName: 'Alex Reed' }, { uid: 'morgan', displayName: 'Morgan Chen' }]
const label = (title, color) => ({ title, color })
const card = (id, stackId, title = 'Card ' + id, data = {}) => ({
	id, boardId: 7, stackId, title, labels: [], assignedUsers: [], duedate: null, overdue: false, done: null, ...data,
})
const examples = [
	card(711, 71, 'Verify the new backup', { duedate: '2026-12-09', overdue: true, labels: [label('Urgent', 'b53e36'), label('Infrastructure', '3578c5')], assignedUsers: names.slice(0, 1) }),
	card(712, 71, 'Review sharing settings', { duedate: '2026-12-18' }),
	card(713, 71, 'Inventory the laptops', { assignedUsers: names }),
	card(721, 72, 'Prepare the release notes', { duedate: '2026-12-12', labels: [label('Product', '7148cc')], assignedUsers: names.slice(0, 1), commentsCount: 2 }),
	card(722, 72, 'Train the support team'),
	card(731, 73, 'Upgrade the build server', { done: 1796910000 }),
]
const tool = (key, data) => ({ structuredContent: { [key]: data } })
const boardsResult = { content: [{ type: 'text', text: JSON.stringify({ boards, truncated: false }) }] }
const stackResult = (boardId, value) => tool('deck', { mode: 'stacks', boardId, stacks: value, truncated: false })
const cardPage = (stackId, offset, cards, boardId = 7) =>
	tool('deck', { mode: 'cards', boardId, stackId, offset, limit: 10, total: cards.length < 10 && offset === 0 ? cards.length : null, cards })
const detail = (value) => tool('deck', {
	mode: 'detail', card: { ...value, description: 'Prepare an overview of the changes and share it with the team.' },
})

const calendar = '/remote.php/dav/calendars/example/team/'
const calendarRoom = '/remote.php/dav/calendars/example/room_shared_by_admin/'
const events = [
	{ uid: 'planning', summary: 'Product planning', start: '2026-12-10T13:30:00Z', end: '2026-12-10T14:30:00Z', calendar: calendarRoom, calendarName: 'Meeting room', color: '#3578c5', participates: true },
	{ uid: 'leave', summary: 'Morgan’s holiday', start: '2026-12-10', end: '2026-12-11', allDay: true, calendar, calendarName: 'Studio', color: '#8895a5', availability: 'free' },
	{ uid: 'standup', summary: 'Studio stand-up', start: '2026-12-12T09:00:00Z', end: '2026-12-12T09:30:00Z', calendar, calendarName: 'Studio', color: '#32975a' },
	{ summary: 'Ocupado', redacted: true, start: '2026-12-12T15:00:00Z', end: '2026-12-12T16:00:00Z', calendar: calendarRoom, calendarName: 'Meeting room', color: '#b57d19' },
].map((event) => ({ availability: 'busy', redacted: false, allDay: false, informative: false, ...event }))
const from = '2026-12-10T00:00:00+00:00'
const to = '2026-12-13T00:00:00+00:00'
const range = (days) => ({ from, to: '2026-12-' + (10 + days) + 'T00:00:00+00:00' })
const agenda = (rows = events, override = {}) => tool('agenda', {
	from, to, timeZone: 'UTC', events: rows, mode: 'week', truncated: false,
	navigation: {
		day: { current: range(1), next: { from: range(1).to, to: range(2).to } },
		week: { current: range(7), next: { from: range(7).to, to: range(14).to } },
	},
	...override,
})
module.exports = { boardsResult, stacks, card, examples, stackResult, cardPage, detail, agenda, events, calendar, from, to }
