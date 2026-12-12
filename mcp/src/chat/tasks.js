/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

(() => {
	const byId = (id) => document.getElementById(id)
	const dictionary = JSON.parse(byId('mcp-translations').textContent)
	const branding = JSON.parse(byId('mcp-branding').textContent)
	const listTool = 'tasks_list_tasks'
	const filters = ['open', 'today', 'completed']
	const groups = {
		overdue: 'Overdue', today: 'Today', upcoming: 'Upcoming days', undated: 'Without a due date', completed: 'Completed tasks',
	}
	let data
	let filter = 'open'
	let initialIncludesCompleted = false
	let capabilities
	let translate = (text) => text
	const actions = createMcpReadActions(render)
	const bridge = createMcpAppBridge({
		name: 'MCP for Cloud Tasks',
		version: '1',
		tools: [listTool],
		onContext(context) {
			translate = applyMcpAppContext(context, dictionary)
			applyMcpBranding(branding)
			render()
		},
		onInput() {
			clear()
		},
		onResult(result) {
			try {
				data = taskResult(result)
				filter = 'open'
				initialIncludesCompleted = data.filters?.includeCompleted === true
				actions.reset()
				render()
			} catch {
				clear('The card is unavailable. Check the response in the chat.')
			}
		},
		onCancel() { clear('Cancelled') },
		onTeardown() { clear() },
	})

	/** Accept only the dedicated projection of the tasks admitted by the server. */
	function taskResult(result) {
		const view = mcpReadObject(result, 'tasksView')
		if (!Array.isArray(view.items) || !['list', 'detail'].includes(view.mode)
			|| typeof view.list?.path !== 'string' || (view.mode === 'list' && (!view.page || !view.filters))) throw new Error('Invalid Tasks result')
		return view
	}

	/** Clear the displayed result and ignore any asynchronous reply to it. */
	function clear(status) {
		data = undefined
		actions.reset(status)
		render()
	}

	/** Render readable content only as plain text and restore the invoking control's focus. */
	function render(focus) {
		byId('tasks-status').textContent = actions.status ? translate(actions.status) : ''
		byId('tasks-view').hidden = !data
		const rows = byId('tasks-rows')
		rows.replaceChildren()
		if (!data) return
		const inList = data.mode === 'list'
		const locale = document.documentElement.lang || 'en'
		const clock = new Intl.DateTimeFormat(locale, { timeZone: data.timeZone, hour: 'numeric', minute: '2-digit' })
		const day = new Intl.DateTimeFormat(locale, { timeZone: 'UTC', month: 'short', day: 'numeric' })
		const dayKey = new Intl.DateTimeFormat('en-CA', { timeZone: data.timeZone, year: 'numeric', month: '2-digit', day: '2-digit', calendar: 'iso8601' })
		byId('tasks-list-name').textContent = data.list.name || translate('Task list')
		byId('tasks-zone').textContent = data.timeZone
		byId('tasks-filter').hidden = !inList
		renderPagination(inList)
		if (inList) {
			for (const name of filters) {
				const button = byId('tasks-' + name)
				button.setAttribute('aria-pressed', String(filter === name))
				button.setAttribute('aria-disabled', String(actions.busy))
			}
			renderGroups(rows, { clock, day, dayKey })
		} else {
			const [item] = data.items
			if (item) rows.append(taskRow(item, 'detail', { clock, day, dayKey }, ''))
		}
		if (focus) byId(focus)?.focus({ preventScroll: true })
	}

	/** Calendar dates are civil days, and timestamp days use the account timezone. */
	function dueDay(due, formatter) {
		if (typeof due !== 'string') return ''
		if (/^\d{4}-\d{2}-\d{2}$/.test(due)) return due
		const instant = new Date(due)
		if (Number.isNaN(+instant)) return ''
		const parts = Object.fromEntries(formatter.formatToParts(instant).map(({ type, value }) => [type, value]))
		return [parts.year.padStart(4, '0'), parts.month.padStart(2, '0'), parts.day.padStart(2, '0')].join('-')
	}

	/** Filter only the admitted page, then group and order its rows. */
	function renderGroups(target, formats) {
		const grouped = new Map(Object.keys(groups).map((key) => [key, []]))
		data.items.forEach((item, index) => {
			const completed = item.status === 'COMPLETED'
			const day = dueDay(item.due, formats.dayKey)
			if (filter === 'completed' ? !completed : completed || item.status === 'CANCELLED' || (filter === 'today' && day !== data.today)) return
			const group = completed ? 'completed' : !day ? 'undated' : day < data.today ? 'overdue' : day === data.today ? 'today' : 'upcoming'
			grouped.get(group).push({ item, day, index })
		})
		for (const [group, rows] of grouped) {
			if (!rows.length) continue
			const section = document.createElement('section')
			const label = mcpReadNode('h3', translate(groups[group]))
			label.id = 'tasks-group-' + group
			section.setAttribute('aria-labelledby', label.id)
			const list = document.createElement('ul')
			for (const { item, index, day } of rows.sort((a, b) => a.day.localeCompare(b.day)
				|| (a.item.priority || 10) - (b.item.priority || 10))) {
				const row = document.createElement('li')
				row.append(taskRow(item, index, formats, group))
				list.append(row)
			}
			section.append(label, list)
			target.append(section)
		}
		if (target.children.length === 0) target.append(mcpReadNode('p', translate('No tasks on this page.'), 'mcp-muted'))
	}

	/** Render the task title, due date and eligible actions using its read result. */
	function taskRow(item, index, formats, group) {
		const row = mcpReadNode('article', '', 'tasks-row')
		const title = mcpReadNode(group === '' ? 'h2' : 'h4', item.summary || translate('Untitled task'), 'tasks-title')
		title.id = 'tasks-title-' + index
		title.setAttribute('dir', 'auto')
		row.append(title)
		const details = mcpReadNode('div', '', 'tasks-details')
		const day = dueDay(item.due, formats.dayKey)
		if (day) {
			const date = formats.day.format(new Date(day + 'T00:00:00Z'))
			const time = day === item.due ? '' : ' · ' + formats.clock.format(new Date(item.due))
			const label = day < data.today && item.status !== 'COMPLETED' && item.status !== 'CANCELLED'
				? translate('Overdue: %s').replace('%s', date + time) : date + time
			const due = mcpReadNode('time', label, 'tasks-due')
			due.setAttribute('datetime', item.due)
			due.dataset.overdue = String(label !== date + time)
			details.append(due)
		}
		if (item.priority > 0) {
			const priority = item.priority < 5 ? 'High priority' : item.priority === 5 ? 'Medium priority' : 'Low priority'
			details.append(mcpReadNode('span', translate(priority), 'tasks-priority'))
		}
		if (group !== 'completed' && ['COMPLETED', 'CANCELLED'].includes(item.status)) {
			details.append(mcpReadNode('span', translate(item.status === 'COMPLETED' ? 'Completed' : 'Cancelled')))
		}
		if (details.children.length > 0) row.append(details)
		if (item.description) {
			const description = mcpReadNode('p', item.description, 'tasks-description')
			description.setAttribute('dir', 'auto')
			row.append(description)
		}
		appendActions(row, title, item, index)
		return row
	}

	/** Offer visible chat requests only for an identifiable task and a capable host. */
	function appendActions(row, title, item, index) {
		if (!capabilities?.message?.text || !item.uid) return
		const use = mcpTaskRequest('use', item.summary, data.list.name, translate)
		if (!use) return
		const displayed = data
		const bar = mcpReadNode('div', '', 'mcp-actions tasks-actions')
		const complete = item.recurring || ['COMPLETED', 'CANCELLED'].includes(item.status) ? null
			: mcpTaskRequest('complete', item.summary, data.list.name, translate)
		for (const [kind, label, text] of [['complete', 'Complete', complete], ['use', 'Use in chat', use]]) {
			if (!text) continue
			const button = mcpReadNode('button', translate(label))
			button.type = 'button'
			button.id = 'tasks-' + kind + '-' + index
			button.setAttribute('aria-describedby', title.id)
			button.setAttribute('aria-disabled', String(actions.busy))
			button.addEventListener('click', (event) => {
				if (event.isTrusted === true && data === displayed) actions.run(() => sendRequest(text), button.id)
			})
			bar.append(button)
		}
		row.append(bar)
	}

	/** Send one user message and distinguish host refusals from an unknown delivery. */
	async function sendRequest(text) {
		try {
			const reply = await bridge.sendMessage([{ type: 'text', text }])
			if (reply?.isError) return 'The host refused the message. Try again or reply in the chat.'
			if (reply && typeof reply === 'object' && !Array.isArray(reply)) return 'Sent to chat'
		} catch (error) {
			if (error instanceof McpAppHostRejection) return 'The host refused the message. Try again or reply in the chat.'
		}
		return 'Delivery could not be verified. Check the chat before trying again.'
	}

	/** The pager follows the server page even when the local filter has no matches. */
	function renderPagination(inList) {
		const page = data.page
		byId('tasks-pagination').hidden = !inList || !capabilities?.serverTools || (!page?.offset && !page?.hasMore)
		byId('tasks-previous').setAttribute('aria-disabled', String(actions.busy || !page?.offset))
		byId('tasks-next').setAttribute('aria-disabled', String(actions.busy || !page?.hasMore || !(page.nextOffset > page.offset)))
	}

	/** Read another page in the original calendar with the original category and parent. */
	function navigate(offset, includeCompleted, nextFilter, focus) {
		if (data?.mode !== 'list' || !capabilities?.serverTools) return
		const { path } = data.list
		const { category, parent } = data.filters
		const args = { calendar: path, limit: data.page.limit, offset, include_completed: includeCompleted }
		if (category !== undefined) args.category = category
		if (parent !== undefined) args.parent = parent
		actions.run(async (current) => {
			const next = taskResult(await bridge.callTool(listTool, args))
			if (!current()) return
			if (next.mode !== 'list' || next.list.path !== path || next.page.offset !== offset) throw new Error('Unexpected Tasks page')
			data = next
			filter = nextFilter
		}, focus)
	}

	for (const name of filters) {
		const id = 'tasks-' + name
		byId(id).addEventListener('click', () => {
			if (data?.mode !== 'list' || actions.busy || filter === name) return
			const includeCompleted = name === 'completed' || initialIncludesCompleted
			if (capabilities?.serverTools && includeCompleted !== data.filters.includeCompleted) {
				navigate(0, includeCompleted, name, id)
			} else {
				filter = name
				actions.reset()
				render(id)
			}
		})
	}
	byId('tasks-previous').addEventListener('click', () => {
		const page = data?.page
		if (page?.offset > 0) navigate(Math.max(0, page.offset - page.limit), data.filters.includeCompleted, filter, 'tasks-previous')
	})
	byId('tasks-next').addEventListener('click', () => {
		const page = data?.page
		if (page?.hasMore && page.nextOffset > page.offset) navigate(page.nextOffset, data.filters.includeCompleted, filter, 'tasks-next')
	})
	bridge.connect().then((host) => {
		capabilities = host
		render()
	}).catch(() => clear('The card is unavailable. Check the response in the chat.'))
})()
