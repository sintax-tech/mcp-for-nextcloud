/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
;(function () {
	'use strict'

	const byId = (id) => document.getElementById(id)
	const dictionary = JSON.parse(byId('mcp-translations').textContent)
	const branding = JSON.parse(byId('mcp-branding').textContent)
	const card = byId('mcp-plan-card')
	const unavailable = byId('mcp-plan-unavailable')
	const rows = byId('mcp-plan-rows')
	const pages = byId('mcp-plan-pages')
	const previous = byId('mcp-plan-prev')
	const next = byId('mcp-plan-next')
	const truncated = byId('mcp-plan-truncated')
	const rowsPerPage = 8
	const groups = {
		target: 'Target', warning: 'Warnings', affected: 'Affected people',
		safeguard: 'Safeguards', diff: 'Changes', detail: 'Details',
	}
	let data
	let page = 0
	let cancelled = false
	let translate = (text) => text

	/** Remove only the plan formatter's inline emphasis, code delimiters and Markdown escapes. */
	function readable(value) {
		const text = typeof value === 'string' ? value : ''
		const escaped = /\\([!"#$%&'()*+,\-./:;<=>?@[\]\\^`_{|}~])/gu
		const markup = /\\[\s\S]|`([^`]+)`|\*\*((?:\\[\s\S]|[^*\\])+?)\*\*|\*((?:\\[\s\S]|[^*\\])+?)\*/gu
		return text.replace(markup, (match, code, strong, emphasis) => {
			if (code !== undefined) return code
			return (strong ?? emphasis ?? match).replace(escaped, '$1')
		})
	}

	/** Create a text node in an allowed element. Plan and receipt values stay inert. */
	function node(tag, text = '') {
		const element = document.createElement(tag)
		element.textContent = text
		return element
	}

	/** Build the side-by-side portion of a diff; absent values are left blank by the renderer. */
	function diff(row) {
		const block = node('div')
		if (row.label) block.append(node('h3', readable(row.label)))
		const list = node('dl')
		list.className = 'mcp-diff'
		for (const [key, label] of [['before', 'Before'], ['after', 'After']]) {
			const side = node('div')
			side.append(node('dt', translate(label)), node('dd', row[key] === undefined ? '—' : readable(row[key])))
			list.append(side)
		}
		block.append(list)
		return block
	}

	/** Put warnings and affected people next to the target before the paginated details. */
	function ordered(items) {
		const priority = ['target', 'warning', 'affected', 'safeguard']
		const p = (row) => {
			const index = priority.indexOf(row.kind)
			return index < 0 ? priority.length : index
		}
		return items.slice().sort((left, right) => p(left) - p(right))
	}

	/** Render one page, grouping adjacent entries without merging text from different rows. */
	function renderRows(items, isPlan) {
		rows.replaceChildren()
		let group, section, list
		for (const row of items) {
			const kind = row.kind === 'field' && isPlan ? 'diff' : (Object.hasOwn(groups, row.kind) ? row.kind : 'detail')
			if (group !== kind) {
				group = kind
				section = node('section')
				section.append(node('h2', translate(groups[kind])))
				rows.append(section)
				list = null
			}
			if (row.kind === 'diff') {
				section.append(diff(row))
				list = null
				continue
			}
			const text = readable(row.text)
			if (row.kind === 'heading' || row.kind === 'quote') {
				section.append(node(row.kind === 'heading' ? 'h3' : 'blockquote', text))
				list = null
			} else {
				if (list === null) {
					list = node('ul')
					section.append(list)
				}
				const item = node('li')
				if (row.label) item.append(node('strong', readable(row.label) + ' · '))
				item.append(node('span', text))
				list.append(item)
			}
		}
	}

	/** Draw the current plan or receipt after a result, a host context update or a page change. */
	function render() {
		if (!data) return
		const count = Math.max(1, Math.ceil(data.rows.length / rowsPerPage))
		card.hidden = false
		unavailable.hidden = true
		const isPlan = data.mode === 'plan'
		const state = translate(isPlan ? 'Proposed change' : 'Execution receipt')
		byId('mcp-view-title').textContent = state
		document.title = state
		byId('mcp-plan-title').textContent = readable(data.title) || state
		byId('mcp-plan-instruction').hidden = !isPlan
		renderRows(ordered(data.rows).slice(page * rowsPerPage, (page + 1) * rowsPerPage), isPlan)
		pages.hidden = count < 2
		previous.disabled = page === 0
		next.disabled = page + 1 >= count
		byId('mcp-plan-page').textContent = translate('Page %1$s of %2$s').replace('%1$s', page + 1).replace('%2$s', count)
		truncated.hidden = !data.truncated
		const more = data.omittedRows > 0 ? translate('More items (%s).').replace('%s', data.omittedRows) + ' ' : ''
		truncated.textContent = more + translate('Some details are shortened. See the response in the chat.')
	}

	/** Clear stale contents when the host cancels or the result does not have a card. */
	function clear(showUnavailable) {
		data = undefined
		page = 0
		rows.replaceChildren()
		byId('mcp-plan-title').textContent = ''
		card.hidden = true
		unavailable.hidden = !showUnavailable
	}

	const bridge = createMcpAppBridge({
		name: 'MCP for Cloud write plan',
		version: '1',
		tools: [],
		onContext(context) {
			translate = applyMcpAppContext(context, dictionary)
			applyMcpBranding(branding)
			render()
		},
		onInput() {
			cancelled = false
			clear(false)
		},
		onResult(result) {
			if (cancelled) return
			const model = result?.structuredContent?.writeCard
			const visibleRows = Array.isArray(model?.rows) ? model.rows.filter((row) => row && typeof row.kind === 'string') : []
			if (result?.isError || !['plan', 'receipt'].includes(model?.mode) || visibleRows.length === 0) {
				clear(true)
				return
			}
			data = { ...model, rows: visibleRows }
			page = 0
			render()
		},
		onCancel() {
			cancelled = true
			clear(true)
		},
	})

	previous.addEventListener('click', () => {
		if (!previous.disabled && data) {
			page--
			render()
			;(previous.disabled ? next : previous).focus()
		}
	})
	next.addEventListener('click', () => {
		if (!next.disabled && data) {
			page++
			render()
			;(next.disabled ? previous : next).focus()
		}
	})
	applyMcpBranding(branding)
	bridge.connect().catch(() => clear(true))
})()
