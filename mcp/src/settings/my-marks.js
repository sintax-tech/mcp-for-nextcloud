/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * The user's own marks (UI-SC): items the user hides from their own MCP clients, and the occurrence protection
 * references the user hands to an administrator. Everything is the signed-in user's own: the routes take the actor from
 * the session, never from the page. The picker reads Deck and Calendar natively for the user; an item the administrator
 * already protects says so and offers no button. A list that cannot be read is said so, never shown as empty.
 * The whole block is drawn inside #mcp-my-marks, so the template only holds the section and its heading.
 */
(function () {
	'use strict'
	const root = document.getElementById('mcp-my-marks')
	if (!root) return
	const MAX_WINDOW_DAYS = 90
	const state = { revision: null, page: 1, receipt: null, referencesPage: 1, collectionPage: 0, collectionCursors: [null], candidatePage: 1, candidateCursors: [null], candidateGeneration: 0, collectionGeneration: 0 }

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
	function day(offset) {
		const date = new Date(Date.now() + offset * 86400000)
		return date.toISOString().slice(0, 10)
	}
	function when(seconds) {
		return new Date(seconds * 1000).toLocaleString()
	}

	/** One JSON call to the app; a refusal becomes an Error carrying the HTTP status. */
	async function call(method, url, body = null, query = null) {
		const encoded = query ? new URLSearchParams(Object.entries(query).filter(([, value]) => value !== '' && value !== null && value !== undefined)).toString() : ''
		const search = encoded ? '?' + encoded : ''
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
			400: t('mcp', 'This request is not valid. Check the search, the dates and the page.'),
			404: t('mcp', 'This item is no longer available.'),
			409: t('mcp', 'Your marks changed in the meantime. The list was loaded again; try once more.'),
		}[error.status] || t('mcp', 'Your marks cannot be read or changed right now. Try again later.')
	}

	const marksStatus = el('p', { role: 'status' })
	marksStatus.setAttribute('aria-live', 'polite')
	const marksList = el('ul', { className: 'mcp-my-marks-list' })
	const undoArea = el('div', { className: 'mcp-my-marks-undo' })
	const pager = el('span', { className: 'mcp-pager' })
	const pickerStatus = el('p', { role: 'status' })
	pickerStatus.setAttribute('aria-live', 'polite')
	const kind = el('select', { id: 'mcp-my-marks-kind' }, [
		el('option', { value: 'card', textContent: t('mcp', 'Deck cards') }),
		el('option', { value: 'event', textContent: t('mcp', 'Calendar events') }),
	])
	const collection = el('select', { id: 'mcp-my-marks-collection' })
	const query = el('input', { type: 'search', id: 'mcp-my-marks-query', maxLength: 100, placeholder: t('mcp', 'Search') })
	const from = el('input', { type: 'date', id: 'mcp-my-marks-from', value: day(0) })
	const to = el('input', { type: 'date', id: 'mcp-my-marks-to', value: day(30) })
	const label = (text, field) => el('label', { htmlFor: field.id, textContent: text }, [field])
	const dates = el('span', { className: 'mcp-my-marks-dates' }, [label(t('mcp', 'Start date'), from), label(t('mcp', 'End date'), to)])
	const candidates = el('ul', { className: 'mcp-my-marks-candidates' })
	const referencesStatus = el('p', { role: 'status' })
	referencesStatus.setAttribute('aria-live', 'polite')
	const referencesList = el('ul', { className: 'mcp-my-references-list' })
	const issued = el('p', { className: 'mcp-my-references-issued' })
	const collectionsPager = el('span', { className: 'mcp-my-marks-collections-pager' })
	const candidatesPager = el('span', { className: 'mcp-my-marks-candidates-pager' })
	const referencesPager = el('span', { className: 'mcp-my-references-pager' })

	root.append(
		el('h3', { textContent: t('mcp', 'Items you hide from your MCP clients') }),
		marksStatus, marksList, pager, undoArea,
		el('h3', { textContent: t('mcp', 'Hide an item') }),
		el('p', { className: 'settings-hint mcp-hint', textContent: t('mcp', 'Only your own MCP clients stop seeing the item. It changes nothing in Deck or Calendar and nothing for other people.') }),
		el('div', { className: 'mcp-toolbar' }, [label(t('mcp', 'Item type'), kind), label(t('mcp', 'Collection'), collection), label(t('mcp', 'Search'), query), dates, button(t('mcp', 'Search'), () => search())]),
		collectionsPager, pickerStatus, candidates, candidatesPager,
		el('h3', { textContent: t('mcp', 'Protection references for the administrator') }),
		el('p', { className: 'settings-hint mcp-hint', textContent: t('mcp', 'A reference lets an administrator protect one occurrence of your event for everyone without seeing its title, date or owner. It can be used once and you can revoke it before it is used.') }),
		issued, referencesStatus, referencesList, referencesPager,
	)

	/** The user's own marks, one page, with titles read again for the user only. */
	async function loadMarks() {
		marksStatus.textContent = t('mcp', 'Loading…')
		try {
			const data = await call('GET', '/api/my/marks', null, { page: state.page })
			state.revision = data.revision
			marksList.replaceChildren(...data.items.map(markRow))
			marksStatus.textContent = data.items.length === 0 ? t('mcp', 'You have not hidden any item.') : ''
			pager.replaceChildren(
				...(state.page > 1 ? [button(t('mcp', 'Previous'), () => { state.page--; loadMarks() })] : []),
				...(data.hasMore ? [button(t('mcp', 'Next'), () => { state.page++; loadMarks() })] : []),
			)
			return data
		} catch (error) {
			state.revision = null
			marksList.replaceChildren()
			pager.replaceChildren()
			marksStatus.textContent = t('mcp', 'Your marks cannot be read right now. Try again later.')
		}
	}
	/** Refresh both snapshots after every successful mutation; no stale closure owns a revision. */
	async function refreshViews() {
		state.revision = null
		const marks = await loadMarks()
		const references = await loadReferences()
		if (!marks || !references || marks.revision !== references.revision) state.revision = null
		else state.revision = marks.revision
	}
	function pageButtons(target, previous, next) {
		target.replaceChildren(...(previous ? [button(t('mcp', 'Previous'), previous)] : []), ...(next ? [button(t('mcp', 'Next'), next)] : []))
	}
	function resetCandidates() {
		state.candidateGeneration++
		state.candidatePage = 1
		state.candidateCursors = [null]
		candidates.replaceChildren()
		candidatesPager.replaceChildren()
	}

	function kindLabel(value) {
		return { card: t('mcp', 'Card'), event: t('mcp', 'Event'), occurrence: t('mcp', 'Occurrence') }[value] || value
	}
	function markRow(mark) {
		const name = mark.found ? mark.title : t('mcp', 'An item that no longer exists or that you can no longer open')
		const context = mark.found && mark.context ? ' · ' + mark.context : ''
		return el('li', {}, [
			el('span', { textContent: kindLabel(mark.kind) + ': ' + name + context }),
			button(t('mcp', 'Show to my MCP clients again'), () => write('DELETE', '/api/my/marks/' + encodeURIComponent(mark.id), { expectedRevision: state.revision })),
		])
	}

	/** One write of the user's own marks; a receipt offers Undo, a conflict reloads before anything else. */
	async function write(method, url, body) {
		if (state.revision === null) {
			marksStatus.textContent = t('mcp', 'Your marks cannot be read right now. Try again later.')
			return
		}
		try {
			const data = await call(method, url, body)
			state.revision = data.revision
			state.receipt = data.changed ? data.receiptId : null
			undoArea.replaceChildren(...(state.receipt ? [button(t('mcp', 'Undo'), undo)] : []))
			await refreshViews()
			if (candidates.children.length > 0) await search(false)
		} catch (error) {
			if (error.status === 409) await refreshViews()
			marksStatus.textContent = refusal(error)
		}
	}
	async function undo() {
		const receipt = state.receipt
		state.receipt = null
		undoArea.replaceChildren()
		if (!receipt) return
		try {
			const data = await call('POST', '/api/my/marks/undo', { receiptId: receipt })
			state.revision = data.revision
			await refreshViews()
		} catch (error) {
			marksStatus.textContent = refusal(error)
		}
	}

	/** Boards or calendars the user reads natively, for the chosen kind. */
	async function loadCollections(reset = true) {
		const generation = ++state.collectionGeneration
		collectionsPager.replaceChildren()
		if (reset) { state.collectionPage = 0; state.collectionCursors = [null] }
		resetCandidates()
		collection.replaceChildren()
		candidates.replaceChildren()
		dates.hidden = kind.value !== 'event'
		pickerStatus.textContent = t('mcp', 'Loading…')
		try {
			const data = await call('GET', '/api/my/marks/candidates/' + kind.value, null, state.collectionCursors[state.collectionPage] === null ? null : { cursor: state.collectionCursors[state.collectionPage] })
			if (generation !== state.collectionGeneration) return
			state.collectionCursors[state.collectionPage + 1] = data.nextCursor
			pageButtons(collectionsPager, state.collectionPage > 0 ? () => { state.collectionPage--; loadCollections(false) } : null, data.nextCursor ? () => { state.collectionPage++; loadCollections(false) } : null)
			collection.replaceChildren(...data.items.map((item) => kind.value === 'card'
				? el('option', { value: item.boardId, textContent: item.title })
				: el('option', { value: item.calendarUri, textContent: item.name })))
			pickerStatus.textContent = data.items.length === 0
				? (kind.value === 'card' ? t('mcp', 'You have no board.') : t('mcp', 'You have no calendar.'))
				: ''
		} catch (error) {
			pickerStatus.textContent = refusal(error)
		}
	}
	function windowQuery() {
		const days = (Date.parse(to.value) - Date.parse(from.value)) / 86400000
		if (!(days > 0 && days <= MAX_WINDOW_DAYS)) return null
		return { from: from.value, to: to.value }
	}
	/** The native candidates of the chosen board or calendar, each with its two booleans. */
	async function search(reset = true) {
		if (reset) resetCandidates()
		const generation = ++state.candidateGeneration
		if (!collection.value) return
		const text = query.value.trim()
		if (text.length > 100) {
			pickerStatus.textContent = t('mcp', 'Search for at most 100 characters.')
			return
		}
		let params
		if (kind.value === 'card') {
			params = { boardId: collection.value, q: text, cursor: state.candidateCursors[state.candidatePage - 1] }
		} else {
			const range = windowQuery()
			if (range === null) {
				pickerStatus.textContent = t('mcp', 'Choose an end date after the start date, at most 90 days later.')
				return
			}
			params = { calendarUri: collection.value, q: text, page: state.candidatePage, ...range }
		}
		pickerStatus.textContent = t('mcp', 'Loading…')
		try {
			const data = await call('GET', '/api/my/marks/candidates/' + kind.value, null, params)
			if (generation !== state.candidateGeneration) return
			candidates.replaceChildren(...data.items.map((item) => kind.value === 'card' ? cardRow(item) : eventRow(item, params)))
			state.candidateCursors[state.candidatePage] = data.nextCursor
			const more = kind.value === 'card' ? Boolean(data.nextCursor) : data.hasMore
			pageButtons(candidatesPager, state.candidatePage > 1 ? () => { state.candidatePage--; search(false) } : null, more ? () => { state.candidatePage++; search(false) } : null)
			pickerStatus.textContent = data.items.length === 0 ? t('mcp', 'Nothing found.') : ''
		} catch (error) {
			candidates.replaceChildren()
			pickerStatus.textContent = refusal(error)
		}
	}
	/** Protected by the administrator: no button, the user cannot lift it. Already hidden: no button either. */
	function action(item, mark) {
		if (item.protectedByAdministrator) return el('span', { className: 'mcp-badge', textContent: t('mcp', 'Protected by the administrator') })
		if (item.markedByYou) return el('span', { className: 'mcp-badge', textContent: t('mcp', 'Hidden by you') })
		return button(t('mcp', 'Hide from my MCP clients'), mark, true)
	}
	function cardRow(item) {
		return el('li', {}, [
			el('span', { textContent: item.title + (item.stackTitle ? ' · ' + item.stackTitle : '') }),
			action(item, () => write('POST', '/api/my/marks', { expectedRevision: state.revision, kind: 'card', cardId: item.cardId })),
		])
	}
	function eventRow(item, params) {
		const selection = { calendarUri: params.calendarUri, objectUri: item.objectUri, uid: item.uid, from: params.from, to: params.to, page: params.page }
		const occurrences = el('ul', { className: 'mcp-my-marks-occurrences' })
		const children = [
			el('span', { textContent: item.title + ' · ' + item.start }),
			action(item, () => write('POST', '/api/my/marks', { expectedRevision: state.revision, kind: 'event', ...selection })),
		]
		if (item.recurring) children.push(button(t('mcp', 'Show occurrences'), () => loadOccurrences(selection, occurrences)), occurrences)
		return el('li', {}, children)
	}
	/** The occurrences of one series, from its exact native selection. */
	async function loadOccurrences(source, target, page = 1) {
		const selection = { ...source, page }
		target.replaceChildren(el('li', { textContent: t('mcp', 'Loading…') }))
		try {
			const data = await call('GET', '/api/my/marks/candidates/occurrence', null, selection)
			target.replaceChildren(...data.items.map((item) => el('li', {}, [
				el('span', { textContent: item.title + ' · ' + item.start }),
				action(item, () => write('POST', '/api/my/marks', { expectedRevision: state.revision, kind: 'occurrence', ...selection, rid: item.rid })),
				button(t('mcp', 'Generate a protection reference for the administrator'), () => issue({ ...selection, rid: item.rid })),
			])))
			if (data.items.length === 0) target.replaceChildren(el('li', { textContent: t('mcp', 'Nothing found.') }))
			const navigation = el('li', { className: 'mcp-my-marks-occurrence-pager' })
			pageButtons(navigation, page > 1 ? () => loadOccurrences(source, target, page - 1) : null, data.hasMore ? () => loadOccurrences(source, target, page + 1) : null)
			target.append(navigation)
		} catch (error) {
			target.replaceChildren(el('li', { textContent: refusal(error) }))
		}
	}

	/** One reference, only on the user's explicit click, for the occurrence just selected natively. */
	async function issue(selection) {
		if (state.revision === null) return
		try {
			const data = await call('POST', '/api/my/marks/references', { expectedRevision: state.revision, ...selection })
			state.revision = data.revision
			issued.replaceChildren(
				el('span', { textContent: t('mcp', 'Give this reference to your administrator:') + ' ' }),
				el('code', { textContent: data.reference }),
				el('span', { textContent: ' ' + t('mcp', 'Valid until {date}.', { date: when(data.expiresAt) }) }),
			)
			await refreshViews()
		} catch (error) {
			if (error.status === 409) await refreshViews()
			issued.textContent = refusal(error)
		}
	}
	async function loadReferences() {
		referencesStatus.textContent = t('mcp', 'Loading…')
		try {
			const data = await call('GET', '/api/my/marks/references', null, { page: state.referencesPage })
			referencesList.replaceChildren(...data.items.map((item) => el('li', {}, [
				el('code', { textContent: item.reference }),
				el('span', { textContent: ' ' + t('mcp', 'Valid until {date}.', { date: when(item.expiresAt) }) }),
				button(t('mcp', 'Revoke'), () => revoke(item.reference)),
			])))
			referencesStatus.textContent = data.items.length === 0 ? t('mcp', 'You have no reference waiting for the administrator.') : ''
			state.revision = data.revision
			pageButtons(referencesPager, state.referencesPage > 1 ? () => { state.referencesPage--; loadReferences() } : null, data.hasMore ? () => { state.referencesPage++; loadReferences() } : null)
			return data
		} catch (error) {
			state.revision = null
			referencesList.replaceChildren()
			referencesPager.replaceChildren()
			referencesStatus.textContent = t('mcp', 'Your protection references cannot be read right now. Try again later.')
		}
	}
	async function revoke(reference) {
		if (state.revision === null) return
		try {
			const data = await call('DELETE', '/api/my/marks/references/' + encodeURIComponent(reference), { expectedRevision: state.revision })
			state.revision = data.revision
			await refreshViews()
		} catch (error) {
			await refreshViews()
			referencesStatus.textContent = refusal(error)
		}
	}

	kind.addEventListener('change', () => loadCollections(true))
	collection.addEventListener('change', resetCandidates)
	for (const field of [query, from, to]) field.addEventListener('input', resetCandidates)
	query.addEventListener('keydown', (event) => { if (event.key === 'Enter') search() })
	refreshViews()
	loadCollections()
})()
