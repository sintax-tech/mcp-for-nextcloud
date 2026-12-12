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
	const isClosed = (item) => item.status === 'COMPLETED' || item.status === 'CANCELLED'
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
		const dates = createMcpTaskDates(locale, data.timeZone, data.today, translate)
		byId('tasks-list-name').textContent = data.list.name || translate('Task list')
		byId('tasks-zone').textContent = data.timeZone
		byId('tasks-filter').hidden = !inList
		renderPagination(inList)
		if (inList) {
			const completedAvailable = canShowCompleted()
			byId('tasks-completed').hidden = !completedAvailable
			byId('tasks-completed-hint').hidden = completedAvailable
			for (const name of filters) {
				const button = byId('tasks-' + name)
				button.setAttribute('aria-pressed', String(filter === name))
				button.setAttribute('aria-disabled', String(actions.busy))
			}
			renderGroups(rows, dates)
		} else {
			const [item] = data.items
			if (item) rows.append(taskRow(item, 'detail', dates, dates.day(item)))
		}
		if (focus) byId(focus)?.focus({ preventScroll: true })
	}

	/** An unproxied Completed filter can only display closed tasks already in the page. */
	function canShowCompleted() {
		return Boolean(capabilities?.serverTools) || data.items.some(isClosed)
	}

	/** Filter only the admitted page, then group and order its rows. */
	function renderGroups(target, dates) {
		const grouped = new Map(Object.keys(groups).map((key) => [key, []]))
		data.items.forEach((item, index) => {
			const closed = isClosed(item)
			const day = dates.day(item)
			if (filter === 'completed' ? !closed : closed || (filter === 'today' && day !== data.today)) return
			const group = closed ? 'completed' : !day ? 'undated' : day < data.today ? 'overdue' : day === data.today ? 'today' : 'upcoming'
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
				row.append(taskRow(item, index, dates, day))
				list.append(row)
			}
			section.append(label, list)
			target.append(section)
		}
		if (target.children.length === 0) {
			const text = data.items.length ? 'No tasks match this filter on this page.' : 'No tasks on this page.'
			target.append(mcpReadNode('p', translate(text), 'mcp-muted'))
		}
	}

	/** Render the task title, due date and eligible actions using its read result. */
	function taskRow(item, index, dates, day) {
		const row = mcpReadNode('article', '', 'tasks-row')
		const name = mcpTaskHasVisibleLabel(item.summary) ? item.summary : translate('Untitled task')
		const title = mcpReadNode(index === 'detail' ? 'h2' : 'h4', name, 'tasks-title')
		title.id = 'tasks-title-' + index
		title.setAttribute('dir', 'auto')
		row.append(title)
		const details = mcpReadNode('div', '', 'tasks-details')
		if (day) {
			const { label, absolute, accessible, overdue, value } = dates.due(item, day, isClosed(item))
			const due = mcpReadNode('time', '', 'tasks-due')
			const visible = mcpReadNode('span', label)
			visible.setAttribute('aria-hidden', 'true')
			due.append(visible, mcpReadNode('span', accessible, 'mcp-read-sr'))
			due.setAttribute('datetime', value)
			due.setAttribute('title', absolute)
			due.setAttribute('aria-label', accessible)
			due.dataset.overdue = String(overdue)
			details.append(due)
		}
		if (item.priority > 0) {
			const level = item.priority < 5 ? 'high' : item.priority === 5 ? 'medium' : 'low'
			const priorityLabels = { high: 'High priority', medium: 'Medium priority', low: 'Low priority' }
			const priority = mcpReadNode('span', translate(priorityLabels[level]), 'tasks-priority')
			priority.dataset.level = level
			details.append(priority)
		}
		if (isClosed(item)) {
			details.append(mcpReadNode('span', translate(item.status === 'COMPLETED' ? 'Task completed' : 'Task cancelled'), 'tasks-state'))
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
		const complete = item.recurring || isClosed(item) ? null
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
			if (name === 'completed' && !canShowCompleted()) return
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
