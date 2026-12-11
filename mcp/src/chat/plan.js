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
	const linkActions = byId('mcp-plan-receipt-actions')
	const linkButton = byId('mcp-plan-open')
	const linkFeedback = byId('mcp-plan-link-feedback')
	const reply = createMcpPlanReply()
	const replyActions = byId('mcp-plan-reply-actions')
	const replyFeedback = byId('mcp-plan-reply-feedback')
	const approval = byId('mcp-plan-approve')
	const cancellation = byId('mcp-plan-cancel')
	const rowsPerPage = 8
	const groups = {
		target: 'Target', warning: 'Warnings', affected: 'Affected people',
		safeguard: 'Safeguards', diff: 'Changes', detail: 'Details',
	}
	let data
	let page = 0
	let cancelled = false
	let canOpenLinks = false
	let canMessage = false
	let openingLink = false
	let linkError = false
	let translate = (text) => text

	/** Remove only the plan formatter's inline emphasis, code delimiters and Markdown escapes. */
	function readable(value) {
		const text = typeof value === 'string' ? value : ''
		const escaped = /\\([!"#$%&'()*+,\-./:;<=>?@[\]\\^`_{|}~])/gu
		return text.replace(mcpPlanInlineMarkup, (match, code, strong, emphasis) => {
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

	/** Isolate the changed span while keeping the surrounding text on both sides. */
	function changes(before, after) {
		const left = [...before]
		const right = [...after]
		let prefix = 0
		let suffix = 0
		const length = Math.min(left.length, right.length)
		while (prefix < length && left[prefix] === right[prefix]) prefix++
		while (prefix + suffix < length && left.at(-1 - suffix) === right.at(-1 - suffix)) suffix++
		return [left, right].map((side) => [
			side.slice(0, prefix).join(''),
			side.slice(prefix, side.length - suffix).join(''),
			side.slice(side.length - suffix).join(''),
		])
	}

	/** Build the side-by-side portion of a diff; absent values are left blank by the renderer. */
	function diff(row) {
		const block = node('div')
		if (row.label) block.append(node('h3', readable(row.label)))
		const list = node('dl')
		list.className = 'mcp-diff'
		const before = row.before === undefined ? '' : readable(row.before)
		const after = row.after === undefined ? '' : readable(row.after)
		const [removed, added] = changes(before, after)
		for (const [key, label, tag, parts] of [['before', 'Before', 'del', removed], ['after', 'After', 'ins', added]]) {
			const side = node('div')
			const value = node('dd', parts[1] === '' ? (parts.join('') || (row[key] === undefined ? '—' : '')) : '')
			if (parts[1] !== '') value.append(node('span', parts[0]), node(tag, parts[1]), node('span', parts[2]))
			side.append(node('dt', translate(label)), value)
			list.append(side)
		}
		block.append(list)
		return block
	}

	/** Read only the dedicated URL carried by a receipt. It is opened by the host after a click. */
	function receiptUrl(model) {
		if (model.mode !== 'receipt' || typeof model.openUrl !== 'string' || !/^https?:\/\//i.test(model.openUrl)) return null
		try {
			const url = new URL(model.openUrl)
			return !url.username && !url.password ? url.href : null
		} catch {
			return null
		}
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
					if (kind === 'safeguard') list.className = 'mcp-chips'
					section.append(list)
				}
				const item = node('li')
				if (kind === 'safeguard') item.append(byId('mcp-plan-shield').content.firstElementChild.cloneNode(true))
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
		const state = translate(isPlan ? 'Plan · nothing saved yet' : 'Done')
		card.dataset.mode = byId('mcp-view-title').dataset.mode = data.mode
		linkActions.hidden = !data.url || !canOpenLinks
		linkButton.hidden = linkActions.hidden
		linkButton.disabled = openingLink
		linkFeedback.textContent = linkError ? translate('Could not open this item in Nextcloud.') : ''
		byId('mcp-view-title').textContent = state
		document.title = state
		byId('mcp-plan-title').textContent = readable(data.title) || state
		byId('mcp-plan-instruction').hidden = !isPlan
		renderReply(isPlan)
		renderRows(ordered(data.rows).slice(page * rowsPerPage, (page + 1) * rowsPerPage), isPlan)
		pages.hidden = count < 2
		previous.disabled = page === 0
		next.disabled = page + 1 >= count
		byId('mcp-plan-page').textContent = translate('Page %1$s of %2$s').replace('%1$s', page + 1).replace('%2$s', count)
		truncated.hidden = !data.truncated
		const more = data.omittedRows > 0 ? translate('More items (%s).').replace('%s', data.omittedRows) + ' ' : ''
		truncated.textContent = more + translate('Some details are shortened. See the response in the chat.')
	}

	function renderReply(isPlan) {
		const visible = isPlan && canMessage && reply.available
		const feedback = {
			sending: 'Sending…',
			confirmed: 'Confirmation sent to the chat.',
			cancelled: 'Cancellation sent to the chat.',
			refused: 'The host refused the message. Try again or reply in the chat.',
			uncertain: 'Delivery could not be verified. Check the chat before trying again.',
			expired: 'This plan is no longer active in this card. Check the chat.',
		}
		replyActions.hidden = !visible
		approval.disabled = cancellation.disabled = !visible || !reply.enabled
		byId('mcp-plan-confirmation').textContent = translate(visible ? 'Nothing is saved until you confirm.' : 'To confirm, reply in the chat.')
		byId('mcp-plan-confirmation').hidden = visible && Boolean(feedback[reply.status])
		replyFeedback.textContent = visible && feedback[reply.status] ? translate(feedback[reply.status]) : ''
	}

	/** Clear stale contents when the host cancels or the result does not have a card. */
	function clear(showUnavailable) {
		reply.invalidate()
		renderReply(false)
		data = undefined
		openingLink = linkError = false
		page = 0
		rows.replaceChildren()
		byId('mcp-plan-title').textContent = ''
		card.hidden = true
		linkButton.hidden = linkActions.hidden = true
		unavailable.hidden = !showUnavailable
	}

	const bridge = createMcpAppBridge({
		name: 'MCP for Cloud write plan',
		version: '1',
		tools: [],
		onContext(context) {
			reply.context(context.toolInfo)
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
			const nextCard = { ...model, rows: visibleRows, url: receiptUrl(model) }
			if (!reply.result(result.structuredContent, nextCard, readable)) return
			openingLink = linkError = false
			data = nextCard
			page = 0
			render()
		},
		onCancel() {
			cancelled = true
			clear(true)
		},
		onTeardown() {
			cancelled = true
			clear(false)
		},
	})

	for (const [button, choice] of [[approval, 'confirmed'], [cancellation, 'cancelled']]) {
		button.addEventListener('click', async (event) => {
			if (!canMessage || data?.mode !== 'plan' || !reply.enabled || event?.isTrusted !== true) return
			const cardAtClick = data
			await reply.send(event, choice, bridge, translate, document.documentElement.lang, render)
			if (data === cardAtClick && !button.disabled) button.focus()
		})
	}
	linkButton.addEventListener('click', async () => {
		if (!canOpenLinks || !data?.url || openingLink) return
		const current = data
		openingLink = true
		linkError = false
		render()
		try {
			const response = await bridge.openLink(current.url)
			if (response?.isError) throw new Error('Link was rejected')
		} catch {
			if (data === current) linkError = true
		} finally {
			if (data === current) {
				openingLink = false
				render()
				linkButton.focus()
			}
		}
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
	bridge.connect().then((capabilities) => {
		canOpenLinks = !!capabilities?.openLinks
		canMessage = !!capabilities?.message?.text
		render()
	}).catch(() => clear(true))
})()
