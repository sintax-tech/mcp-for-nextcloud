/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * Item protections of the Data protection tab (UI-SC): opaque entries only. The administrator sees the kind of each
 * entry, how many rules it holds and when its rule was created, never a title, a date of the item, an owner or a UID;
 * a user's private mark is shown as "Personal mark". Rules are added by the identifier the administrator supplies (a
 * card id, an event UID or a protection reference the owner generated). Removal and undo go through the same opaque id
 * and receipt. The whole block is drawn inside #mcp-item-protections; the template only holds the section and heading.
 */
(function () {
	'use strict'
	const root = document.getElementById('mcp-item-protections')
	if (!root) return
	const state = { revision: null, page: 1, receipt: null }

	function el(tag, props = {}, children = []) {
		const node = document.createElement(tag)
		Object.assign(node, props)
		node.append(...children)
		return node
	}
	function button(text, action, primary = false) {
		const node = el('button', { type: 'button', textContent: text, className: primary ? 'primary' : '' })
		node.addEventListener('click', action)
		return node
	}

	async function call(method, url, body = null, query = null) {
		const search = query ? '?' + new URLSearchParams(query).toString() : ''
		const response = await fetch(OC.generateUrl('/apps/mcp' + url) + search, {
			method,
			headers: { Accept: 'application/json', 'Content-Type': 'application/json', requesttoken: OC.requestToken },
			body: body === null ? undefined : JSON.stringify(body),
		})
		const data = await response.json().catch(() => ({}))
		if (!response.ok) {
			const error = new Error(String(response.status))
			error.status = response.status
			throw error
		}
		return data
	}
	function refusal(error) {
		return {
			400: t('mcp', 'The identifier is not valid for this kind of item.'),
			404: t('mcp', 'This protection or reference is not available. A reference can be used only once and expires.'),
			409: t('mcp', 'The protections changed in the meantime. The list was loaded again; try once more.'),
		}[error.status] || t('mcp', 'The item protections cannot be read or changed right now. Try again later.')
	}
	/** Origin and reach come from the stable type alone; anything personal is just "Personal mark". */
	function typeLabel(type) {
		return {
			'deck.card': t('mcp', 'Deck card, for everyone'),
			'admin.uid': t('mcp', 'Calendar event, every copy'),
			'admin.owner_uid': t('mcp', 'Calendar event of one owner'),
			'occurrence.admin.uid': t('mcp', 'Event occurrence, every copy'),
			'occurrence.admin.owner_uid': t('mcp', 'Event occurrence of one owner'),
		}[type] || (type.includes('personal') ? t('mcp', 'Personal mark') : t('mcp', 'Protection'))
	}

	const status = el('p', { role: 'status' })
	status.setAttribute('aria-live', 'polite')
	const summary = el('p', { className: 'settings-hint mcp-hint' })
	const list = el('ul', { className: 'mcp-item-protections-list' })
	const pager = el('span', { className: 'mcp-pager' })
	const undoArea = el('div', { className: 'mcp-item-protections-undo' })
	const kind = el('select', { id: 'mcp-item-protection-kind' }, [
		el('option', { value: 'card', textContent: t('mcp', 'Deck card ID') }),
		el('option', { value: 'event:scheduled', textContent: t('mcp', 'Event UID, every copy') }),
		el('option', { value: 'event:common', textContent: t('mcp', 'Event UID of one owner') }),
		el('option', { value: 'occurrence', textContent: t('mcp', 'Protection reference from the owner') }),
	])
	const identifier = el('input', { type: 'text', id: 'mcp-item-protection-identifier', maxLength: 255, placeholder: t('mcp', 'Identifier') })
	const owner = el('input', { type: 'text', id: 'mcp-item-protection-owner', maxLength: 64, placeholder: t('mcp', 'Owner user ID'), hidden: true })

	const label = (text, field) => el('label', { htmlFor: field.id, textContent: text }, [field])
	const ownerLabel = label(t('mcp', 'Owner user ID'), owner)
	ownerLabel.hidden = true

	root.append(
		el('p', { className: 'settings-hint mcp-hint', textContent: t('mcp', 'Hide single items from every MCP client by their identifier. This list never shows titles, dates or who owns an item; it cannot be used to look into anyone\'s data.') }),
		el('div', { className: 'mcp-toolbar' }, [label(t('mcp', 'Item type'), kind), label(t('mcp', 'Identifier'), identifier), ownerLabel, button(t('mcp', 'Protect'), add, true)]),
		status, summary, list, pager, undoArea,
	)

	async function load() {
		status.textContent = t('mcp', 'Loading…')
		try {
			const data = await call('GET', '/api/protections/items', null, { page: state.page })
			state.revision = data.revision
			list.replaceChildren(...data.entries.map(row))
			summary.textContent = t('mcp', 'Rules in total: {count}', { count: data.totalRules })
			status.textContent = data.entries.length === 0 ? t('mcp', 'No item is protected.') : ''
			pager.replaceChildren(
				...(state.page > 1 ? [button(t('mcp', 'Previous'), () => { state.page--; load() })] : []),
				...(data.hasMore ? [button(t('mcp', 'Next'), () => { state.page++; load() })] : []),
			)
		} catch (error) {
			state.revision = null
			list.replaceChildren()
			pager.replaceChildren()
			summary.textContent = ''
			status.textContent = t('mcp', 'The item protections cannot be read right now. Try again later.')
		}
	}
	function row(entry) {
		return el('li', {}, [
			el('span', { textContent: typeLabel(entry.type) + ' · ' + t('mcp', 'Rules: {count}', { count: entry.rules }) + ' · ' + new Date(entry.createdAt * 1000).toLocaleString() }),
			button(t('mcp', 'Remove'), () => write('DELETE', '/api/protections/items/' + encodeURIComponent(entry.id), { expectedRevision: state.revision })),
		])
	}
	async function add() {
		const value = identifier.value.trim()
		if (value === '') {
			status.textContent = t('mcp', 'Enter the identifier first.')
			return
		}
		const [chosen, eventType] = kind.value.split(':')
		const body = { expectedRevision: state.revision, kind: chosen, identifier: value }
		if (eventType) body.eventType = eventType
		if (eventType === 'common') body.owner = owner.value.trim()
		await write('POST', '/api/protections/items', body)
		identifier.value = ''
	}
	async function write(method, url, body) {
		if (state.revision === null) {
			status.textContent = t('mcp', 'The item protections cannot be read right now. Try again later.')
			return
		}
		try {
			const data = await call(method, url, body)
			state.revision = data.revision
			state.receipt = data.changed ? data.receiptId : null
			undoArea.replaceChildren(...(state.receipt ? [button(t('mcp', 'Undo'), undo)] : []))
			await load()
		} catch (error) {
			if (error.status === 409) await load()
			status.textContent = refusal(error)
		}
	}
	async function undo() {
		const receipt = state.receipt
		state.receipt = null
		undoArea.replaceChildren()
		if (!receipt) return
		try {
			await call('POST', '/api/protections/items/undo', { receiptId: receipt })
			await load()
		} catch (error) {
			status.textContent = refusal(error)
		}
	}

	kind.addEventListener('change', () => { owner.hidden = ownerLabel.hidden = kind.value !== 'event:common' })
	load()
})()
