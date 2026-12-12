/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const { readFileSync, writeFileSync } = require('node:fs')
const { join } = require('node:path')
const { chromium } = require('playwright-core')
const { PNG } = require('pngjs')
const plans = require('../../tests/fixtures/chat-plan/examples.json')
const { agendaFixture } = require('../../tests/Frontend/fixtures/calendar-availability.cjs')
const files = require('../../tests/Frontend/fixtures/files-browser.cjs')
const reads = require('../../tests/Frontend/fixtures/read-views.cjs')
const taskCards = require('../../tests/Frontend/fixtures/tasks-view.cjs')

const width = 720
const captureUrl = 'https://capture.example.invalid/'
const reference = new Date('2026-12-10T12:00:00Z')
const agenda = agendaFixture(reference)
const logo = '<svg xmlns="http://www.w3.org/2000/svg" width="160" height="36" viewBox="0 0 160 36"><rect width="160" height="36" rx="7" fill="#1669a8"/><circle cx="18" cy="18" r="6" fill="#fff"/><text x="32" y="23" font-family="sans-serif" font-size="14" font-weight="700" fill="#fff">EXAMPLE CLOUD</text></svg>'
const brand = { ...agenda.branding, logo: 'data:image/svg+xml;base64,' + Buffer.from(logo).toString('base64') }
const contracts = '/Contracts'
const proposal = 'Proposal & revision #02.docx'
const imageName = 'Facade.png'
const proposalPath = `${contracts}/${proposal}`
const filePage = files.folder(contracts, [
	{ ...files.row('600', `${contracts}/Archive`, 'httpd/unix-directory', null, files.imageFile.mtime), isDir: true },
	{ ...files.imageFile, path: `${contracts}/${imageName}`, name: imageName },
	{ ...files.textFile, path: proposalPath, name: proposal },
])
const filePreview = {
	content: [{
		...files.textPreview.content[0],
		text: 'Service proposal\n\nScope\nReview the presentation materials and deliver the final files in two formats.\n\nTimeline\nTen business days after the proposal is approved.',
	}],
}
const receipt = structuredClone(plans.receipt)
receipt.structuredContent.writeCard.openUrl = 'https://cloud.example/nextcloud/f/42'
const myDay = {
	content: [{ type: 'text', text: '{}' }],
	structuredContent: {
		myDay: {
			date: '2026-12-10',
			timeZone: 'UTC',
			calendar: {
				available: true,
				count: 3,
				truncated: false,
				events: [
					{ start: '2026-12-10T09:00:00Z', end: '2026-12-10T09:30:00Z', allDay: false, calendarName: 'Studio', color: '#32975a', availability: 'busy', redacted: false, summary: 'Studio stand-up', informative: false, participates: false },
					{ start: '2026-12-10T13:30:00Z', end: '2026-12-10T14:30:00Z', allDay: false, calendarName: 'Meeting room', color: '#3578c5', availability: 'busy', redacted: false, summary: 'Product planning', informative: false, participates: true },
					{ start: '2026-12-10T16:00:00Z', end: '2026-12-10T16:30:00Z', allDay: false, calendarName: 'Studio', color: '#32975a', availability: 'busy', redacted: false, summary: 'Release review', informative: false, participates: true },
				],
			},
			tasks: {
				available: true,
				overdueCount: 1,
				todayCount: 2,
				truncated: false,
				tasks: [
					{ summary: 'Verify the new backup', due: '2026-12-09', allDay: true, overdue: true, priority: 1, calendarName: 'Operations' },
					{ summary: 'Review sharing settings', due: '2026-12-10T17:00:00Z', allDay: false, overdue: false, priority: 5, calendarName: 'Operations' },
					{ summary: 'Prepare release notes', due: '2026-12-10', allDay: true, overdue: false, priority: 0, calendarName: 'Studio' },
				],
			},
			mail: {
				available: true,
				unreadCount: 12,
				countExact: true,
				truncated: true,
				messages: [
					{ sender: 'Alex Reed', subject: 'Updated proposal draft', date: '2026-12-10T11:12:00Z' },
					{ sender: 'Morgan Chen', subject: 'December schedule', date: '2026-12-10T08:40:00Z' },
					{ sender: 'Operations', subject: 'Monthly status summary', date: '2026-12-09T17:30:00Z' },
				],
			},
			talk: {
				available: true,
				unreadConversations: 2,
				conversationsExact: true,
				mentionCount: 2,
				mentionScanLimited: false,
				truncated: false,
				conversations: [
					{ roomName: 'Studio projects', unreadCount: 3, mentions: 2, inspected: true, author: 'Alex Reed', preview: '@morgan can you check the timeline?' },
					{ roomName: 'Morgan Chen', unreadCount: 1, mentions: 0, inspected: true, author: null, preview: null },
				],
			},
		},
	},
}

const mailRows = [
	{ id: 123, name: 'Example Supply', subject: 'December invoice', preview: 'Here is the invoice for this month.', date: '2026-12-12T08:12:00-03:00', unread: true, hasAttachments: true },
	{ id: 124, name: 'Ana Souza', subject: 'Project planning', preview: 'Can we move the review to Tuesday?', date: '2026-12-11T16:40:00-03:00', unread: true },
	{ id: 125, name: 'IT Support', subject: 'Ticket #1042 updated', preview: 'The support team replied.', date: '2026-12-11T14:05:00-03:00', unread: true },
	{ id: 126, name: 'Carlos Lima', subject: 'Workshop materials', preview: 'Here are the notes from our call.', date: '2026-12-10T09:30:00-03:00', unread: false },
].map(({ name, ...row }) => ({ ...row, mailboxId: 5, from: [{ name, email: 'contact@example.invalid' }] }))
const mail = (data) => ({ structuredContent: { mail: data } })
const mailViews = {
	'mail-inbox': {
		bundle: 'mail',
		arguments: { mailbox_id: 5 },
		result: mail({
			mode: 'inbox', folders: [{ mailboxId: 5, path: 'Inbox' }], messages: mailRows, count: mailRows.length,
			nextCursor: 'fixture-next-page', skippedCount: 0,
			navigation: { tool: 'mail_list_messages', arguments: { mailbox_id: 5 } },
		}),
		waitFor: '#mail-row-123',
	},
	'mail-message': {
		bundle: 'mail',
		arguments: { message_id: 123 },
		result: mail({ mode: 'message', message: {
			...mailRows[0], to: [{ name: 'Alex Rivera', email: 'alex@example.invalid' }], canRequest: true,
			body: { text: 'Hello Alex,\n\nHere is the December invoice. Payment is due on December 20.\n\nThank you,\nExample Supply', truncated: false },
			attachments: [{ id: '2', name: 'invoice-december.pdf', size: 84000, canRequest: true }], attachmentCount: 1,
		} }),
		waitFor: '#mail-reply',
	},
}

const talkTime = Math.floor(reference.getTime() / 1000)
const talkRooms = [
	{ token: 'launch01', displayName: 'Product Launch', type: 2, unreadMessages: 3, lastActivity: talkTime - 180, archived: false },
	{ token: 'design02', displayName: 'Design Review', type: 2, unreadMessages: 2, lastActivity: talkTime - 900, archived: false },
	{ token: 'ops00003', displayName: 'Operations', type: 2, unreadMessages: 1, lastActivity: talkTime - 1800, archived: false },
]
const talkMessages = {
	launch01: [
		{ id: '101', type: 'comment', text: 'Release checklist is ready for final review.', actorDisplayName: 'Clara', timestamp: talkTime - 720, attachmentId: null },
		{ id: '102', type: 'comment', text: 'Translations for all four languages are merged.', actorDisplayName: 'Lucas', timestamp: talkTime - 420, attachmentId: null },
		{ id: '103', type: 'comment', text: 'Can we confirm the rollout window for 14:00 UTC?', actorDisplayName: 'Clara', timestamp: talkTime - 180, attachmentId: null },
	],
	design02: [
		{ id: '201', type: 'comment', text: 'Updated the spacing tokens for dark mode.', actorDisplayName: 'Maya', timestamp: talkTime - 900, attachmentId: null },
	],
	ops00003: [
		{ id: '301', type: 'comment', text: 'Nightly backup finished on schedule.', actorDisplayName: 'Daniel', timestamp: talkTime - 1800, attachmentId: null },
	],
}
const talkHelperResult = (messages) => ({ content: [{ type: 'text', text: JSON.stringify({ messages }) }] })

const views = {
	plan: { arguments: {}, result: plans['text-edit'] },
	availability: { arguments: agenda.arguments, result: agenda.result },
	files: {
		arguments: { path: contracts },
		result: filePage,
		preview: { path: proposalPath, result: filePreview },
	},
}

const extras = {
	receipt: { bundle: 'plan', arguments: {}, result: receipt },
	'files-list': { ...views.files, bundle: 'files', preview: null },
}

const talkViews = {
	talk: {
		arguments: {},
		result: {
			structuredContent: { talk: { mode: 'unread', conversations: talkRooms, nextCursor: null } },
		},
		calls: [
			...talkRooms.map(({ token }) => ({
				name: 'talk_read_messages',
				arguments: { conversation_token: token, limit: 1 },
				result: talkHelperResult([talkMessages[token].at(-1)]),
			})),
			{
				name: 'talk_read_messages',
				arguments: { conversation_token: 'launch01', limit: 10 },
				result: talkHelperResult(talkMessages.launch01),
			},
		],
		waitFor: '#talk-conv-launch01',
	},
}

const readViews = {
	plan: { ...views.plan, waitFor: '#mcp-plan-approve' },
	deck: {
		arguments: { boardId: 7 },
		result: reads.stackResult(7, reads.stacks),
		calls: [
			{ name: 'deck_list_boards', arguments: {}, result: reads.boardsResult },
			...reads.stacks.map(({ id }) => ({
				name: 'deck_list_cards',
				arguments: { stackId: id, limit: 10, offset: 0 },
				result: reads.cardPage(id, 0, reads.examples.filter((card) => card.stackId === id)),
			})),
		],
		waitFor: '#deck-card-731',
	},
	agenda: {
		arguments: { from: reads.from, to: reads.to },
		result: reads.agenda(),
		waitFor: '#agenda-event-2',
	},
	tasks: {
		arguments: { calendar: taskCards.calendar },
		result: taskCards.taskResult(undefined, { nextOffset: 5 }),
		waitFor: '#tasks-complete-0',
	},
	...mailViews,
	...talkViews,
	'my-day': {
		arguments: {},
		result: myDay,
		waitFor: '#myday-open-calendar',
	},
}

/** Emulate the MCP Apps host. The sandbox only receives generic fixture replies. */
function mount({ html, theme, fixture }) {
	const frame = document.createElement('iframe')
	frame.title = 'MCP Apps view'
	frame.setAttribute('sandbox', 'allow-scripts')
	frame.style.cssText = 'display:block;width:100%;height:900px;border:0'
	window.addEventListener('message', (event) => {
		const { source, data } = event
		if (source !== frame.contentWindow || data?.jsonrpc !== '2.0') return
		const send = (message) => source.postMessage({ jsonrpc: '2.0', ...message }, '*')
		switch (data.method) {
		case 'ui/initialize':
			send({ id: data.id, result: {
				protocolVersion: '2026-01-26',
				hostCapabilities: { serverTools: {}, message: { text: {} }, openLinks: {} },
				hostContext: { theme, locale: 'en-US' },
			} })
			break
		case 'ui/notifications/initialized':
			send({ method: 'ui/notifications/tool-input', params: { arguments: fixture.arguments } })
			send({ method: 'ui/notifications/tool-result', params: fixture.result })
			break
		case 'ui/message':
			send({ id: data.id, result: {} })
			break
		case 'tools/call':
			const match = fixture.calls?.find((call) => call.name === data.params.name
				&& JSON.stringify(call.arguments) === JSON.stringify(data.params.arguments))
			if (match) {
				send({ id: data.id, result: match.result })
			} else if (fixture.preview && data.params.name === 'files_read' && data.params.arguments.path === fixture.preview.path) {
				send({ id: data.id, result: fixture.preview.result })
			} else {
				send({ id: data.id, error: { code: -32601, message: 'No fixture for this tool call' } })
			}
			break
		}
	})
	document.body.style.margin = '0'
	frame.srcdoc = html
	document.body.append(frame)
}

async function capture(browser, view, theme, fixture, output) {
	const context = await browser.newContext({
		viewport: { width, height: 900 }, deviceScaleFactor: 1, timezoneId: 'UTC', locale: 'en-US',
	})
	try {
		await context.route('**/*', (route) => route.request().url() === captureUrl
			? route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>MCP Apps capture</title>' })
			: route.abort())
		const page = await context.newPage()
		await page.goto(captureUrl)
		await page.clock.setFixedTime(reference)
		const bundle = readFileSync(join(__dirname, '../../js', `mcp-chat-${fixture.bundle ?? view}.html`), 'utf8')
		const brandingSlot = 'id="mcp-branding">{}'
		if (!bundle.includes(brandingSlot)) throw new Error(`Missing branding slot in ${view} bundle`)
		const html = bundle.replace(brandingSlot, 'id="mcp-branding">' + JSON.stringify(brand))
		await page.evaluate(mount, { html, theme, fixture })

		const frame = page.frameLocator('iframe')
		if (fixture.waitFor) await frame.locator(fixture.waitFor).waitFor()
		if (view === 'availability') {
			await frame.locator('.mcp-slot[data-status="free"]').first().waitFor()
		}
		if (fixture.preview) {
			await frame.locator('#mcp-files-entries button').filter({ hasText: proposal }).click()
			await frame.locator('#mcp-files-text').waitFor()
			await frame.locator('#mcp-files-select').click()
			await frame.locator('#mcp-files-preview-status[data-sent="true"]').waitFor()
		}
		if (view === 'files-list') await frame.locator('#mcp-files-entries button').first().waitFor()
		if (view === 'receipt') await frame.locator('#mcp-plan-open').waitFor()
		if (view === 'talk') {
			await frame.locator('#talk-conv-ops00003 .talk-row-preview', { hasText: 'Daniel:' }).waitFor()
			await frame.locator('#talk-conv-launch01').click()
			await frame.locator('#talk-reply').waitFor()
		}
		const main = frame.locator('main')
		await main.waitFor()
		await main.evaluate(async (element) => { await element.ownerDocument.fonts.ready })
		const logo = frame.locator('#mcp-brand-logo')
		await logo.evaluate((image) => image.decode())
		const box = await logo.boundingBox()
		if (!box?.width) throw new Error(`The logo was not rendered in ${view} (${theme})`)

		const screenshot = await frame.locator('body').screenshot({ animations: 'disabled', caret: 'hide', scale: 'css' })
		const pixels = PNG.sync.read(screenshot)
		if (pixels.width !== width) throw new Error(`Unexpected capture width for ${view}: ${pixels.width}`)
		const compressed = PNG.sync.write(pixels, { colorType: 2, deflateLevel: 9 })
		const image = compressed.length < screenshot.length ? compressed : screenshot
		const name = `${view}-${theme}.png`
		writeFileSync(join(output, name), image)
		console.log(`${name} ${pixels.width}×${pixels.height} ${image.length} bytes`)
	} finally {
		await context.close()
	}
}

async function main() {
	const output = process.argv[2]
	if (!output) throw new Error('Pass the directory for the PNG files')
	const executablePath = process.env.MCP_CAPTURE_CHROMIUM
	const browser = await chromium.launch({ executablePath })
	try {
		const sets = { '--extras': extras, '--1.7.1': readViews, '--mail': mailViews, '--talk': talkViews, '--my-day': { 'my-day': readViews['my-day'] } }
		const selected = process.argv[3] ? sets[process.argv[3]] : views
		if (!selected) throw new Error('Expected --extras, --1.7.1, --mail, --talk or --my-day')
		for (const [view, fixture] of Object.entries(selected)) {
			for (const theme of ['light', 'dark']) {
				await capture(browser, view, theme, fixture, output)
			}
		}
	} finally {
		await browser.close()
	}
}
main().catch((error) => {
	console.error(error)
	process.exitCode = 1
})
