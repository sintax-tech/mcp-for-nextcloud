/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

(() => {
	const byId = (id) => document.getElementById(id)
	const dictionary = JSON.parse(byId('mcp-translations').textContent)
	const branding = JSON.parse(byId('mcp-branding').textContent)
	const messages = {
		calendar: 'Show my calendar for today',
		tasks: 'Show my tasks',
		mail: 'Show my inbox',
		talk: 'Show my unread Talk conversations',
	}
	const blocks = ['calendar', 'tasks', 'mail', 'talk']
	let translate = (key) => key
	let capabilities
	let data = null
	let unavailable = false
	let statusKey = ''
	let sending = false
	let locked = false
	let closed = false
	let generation = 0

	const canMessage = () => !closed && capabilities?.message?.text != null

	const bridge = createMcpAppBridge({
		name: 'Nextcloud My Day',
		version: '1.7.1',
		tools: [],
		onContext(context) {
			translate = applyMcpAppContext(context, dictionary)
			applyMcpBranding(branding)
			render()
		},
		onResult(result) {
			generation++
			sending = false
			locked = false
			statusKey = ''
			const view = extractMyDay(result)
			data = view
			unavailable = view === null
			render()
		},
		onCancel() {
			generation++
			sending = false
			statusKey = 'Cancelled'
			render()
		},
		onTeardown() {
			generation++
			sending = false
			closed = true
			render()
		},
	})

	function extractMyDay(result) {
		if (result?.isError === true) return null
		const view = result?.structuredContent?.myDay
		if (!view || typeof view !== 'object' || Array.isArray(view)) return null
		if (typeof view.date !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(view.date)) return null
		for (const key of blocks) {
			if (!view[key] || typeof view[key] !== 'object' || Array.isArray(view[key])) return null
		}
		return view
	}

	function render() {
		const hasData = data !== null
		byId('myday-header').hidden = !hasData
		byId('myday-grid').hidden = !hasData
		byId('myday-unavailable').hidden = !unavailable
		byId('myday-status').textContent = statusKey ? translate(statusKey) : ''
		if (!hasData) return

		const locale = document.documentElement.lang || 'en'
		const fmt = mcpMyDayFormatters(locale, data.timeZone)
		byId('myday-date').textContent = fmt.dayHeading(data.date)
		byId('myday-zone').textContent = fmt.zone

		const available = {
			calendar: mcpMyDayRenderCalendar(data.calendar, byId('myday-calendar-count'), byId('myday-calendar-body'), fmt, translate),
			tasks: mcpMyDayRenderTasks(data.tasks, byId('myday-tasks-count'), byId('myday-tasks-body'), fmt, translate),
			mail: mcpMyDayRenderMail(data.mail, byId('myday-mail-count'), byId('myday-mail-body'), fmt, data.date, translate),
			talk: mcpMyDayRenderTalk(data.talk, byId('myday-talk-count'), byId('myday-talk-body'), translate),
		}
		const showLinks = canMessage()
		for (const key of blocks) {
			const button = byId('myday-open-' + key)
			button.hidden = !showLinks || !available[key]
			button.disabled = sending || locked || closed
		}
	}

	async function openBlock(event, key) {
		if (event?.isTrusted !== true || !canMessage() || sending || locked || !data?.[key]?.available) return
		const token = ++generation
		const text = translate(messages[key])
		sending = true
		statusKey = 'Sending…'
		render()
		try {
			const result = await bridge.sendMessage([{ type: 'text', text }])
			if (token !== generation || closed) return
			if (result?.isError === true) {
				statusKey = 'The host refused the message. Try again or reply in the chat.'
			} else if (result && typeof result === 'object' && !Array.isArray(result)) {
				statusKey = 'Request sent to the chat.'
			} else {
				locked = true
				statusKey = 'Delivery could not be verified. Check the chat before trying again.'
			}
		} catch (error) {
			if (token !== generation || closed) return
			if (error instanceof McpAppHostRejection) {
				statusKey = 'The host refused the message. Try again or reply in the chat.'
			} else {
				locked = true
				statusKey = 'Delivery could not be verified. Check the chat before trying again.'
			}
		} finally {
			if (token === generation) {
				sending = false
				render()
			}
		}
	}

	for (const key of blocks) {
		byId('myday-open-' + key).addEventListener('click', (event) => openBlock(event, key))
	}

	bridge.connect().then((host) => {
		capabilities = host
		render()
	}).catch(() => {
		unavailable = data === null
		render()
	})
})()
