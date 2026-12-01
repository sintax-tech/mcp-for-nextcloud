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
	const state = { marksRevision: null, referencesRevision: null, marksGeneration: 0, referencesGeneration: 0, page: 1, receipt: null, referencesPage: 1, collectionPage: 0, collectionCursors: [null], candidatePage: 1, candidateCursors: [null], candidateGeneration: 0, collectionGeneration: 0, collectionPending: false, candidatePending: false }
	const occurrenceRequests = new WeakMap()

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
	async function loadMarks(page = state.page) {
		const generation = ++state.marksGeneration
		marksStatus.textContent = t('mcp', 'Loading…')
		pager.replaceChildren()
		try {
			const data = await call('GET', '/api/my/marks', null, { page })
			if (generation !== state.marksGeneration) return
			state.page = page
			state.marksRevision = data.revision
			marksList.replaceChildren(...data.items.map((mark) => markRow(mark, data.revision)))
			marksStatus.textContent = data.items.length === 0 ? t('mcp', 'You have not hidden any item.') : ''
			pageButtons(pager,
				page > 1 ? () => { if (generation === state.marksGeneration) loadMarks(page - 1) } : null,
				data.hasMore ? () => { if (generation === state.marksGeneration) loadMarks(page + 1) } : null)
			return data
		} catch (error) {
			if (generation !== state.marksGeneration) return
			state.marksRevision = null
			marksList.replaceChildren()
			pager.replaceChildren()
			marksStatus.textContent = t('mcp', 'Your marks cannot be read right now. Try again later.')
		}
	}
	/** Refresh both independent snapshots after mutations; each displayed action retains its own revision. */
	async function refreshViews() {
		await Promise.all([loadMarks(), loadReferences()])
		if (state.candidatePending || candidates.children.length > 0) {
			state.candidateGeneration++
			state.candidatePending = false
			await search(false)
		}
	}
	function pageButtons(target, previous, next) {
		target.replaceChildren(...(previous ? [button(t('mcp', 'Previous'), previous)] : []), ...(next ? [button(t('mcp', 'Next'), next)] : []))
	}
	function resetCandidates() {
		state.candidateGeneration++
		state.candidatePending = false
		state.candidatePage = 1
		state.candidateCursors = [null]
		candidates.replaceChildren()
		candidatesPager.replaceChildren()
	}

	function kindLabel(value) {
		return { card: t('mcp', 'Card'), event: t('mcp', 'Event'), occurrence: t('mcp', 'Occurrence') }[value] || value
	}
	function markRow(mark, revision) {
		const name = mark.found ? mark.title : t('mcp', 'An item that no longer exists or that you can no longer open')
		const context = mark.found && mark.context ? ' · ' + mark.context : ''
		return el('li', {}, [
			el('span', { textContent: kindLabel(mark.kind) + ': ' + name + context }),
			button(t('mcp', 'Show to my MCP clients again'), () => write('DELETE', '/api/my/marks/' + encodeURIComponent(mark.id), { expectedRevision: revision })),
		])
	}

	/** One write of the user's own marks; a receipt offers Undo, a conflict reloads before anything else. */
	async function write(method, url, body) {
		if (body.expectedRevision === null) {
			marksStatus.textContent = t('mcp', 'Your marks cannot be read right now. Try again later.')
			return
		}
		try {
			const data = await call(method, url, body)
			state.receipt = data.changed ? data.receiptId : null
			undoArea.replaceChildren(...(state.receipt ? [button(t('mcp', 'Undo'), undo)] : []))
			await refreshViews()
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
			await call('POST', '/api/my/marks/undo', { receiptId: receipt })
			await refreshViews()
		} catch (error) {
			marksStatus.textContent = refusal(error)
		}
	}

	/** Boards or calendars the user reads natively, for the chosen kind. */
	async function loadCollections(reset = true, page = state.collectionPage) {
		if (!reset && state.collectionPending) return
		if (reset) { page = 0; state.collectionCursors = [null] }
		const cursor = state.collectionCursors[page]
		if (page > 0 && typeof cursor !== 'string') return
		const chosenKind = kind.value
		const generation = ++state.collectionGeneration
		state.collectionPending = true
		collectionsPager.replaceChildren()
		resetCandidates()
		collection.replaceChildren()
		dates.hidden = chosenKind !== 'event'
		pickerStatus.textContent = t('mcp', 'Loading…')
		try {
			const data = await call('GET', '/api/my/marks/candidates/' + chosenKind, null, cursor === null ? null : { cursor })
			if (generation !== state.collectionGeneration) return
			state.collectionPage = page
			state.collectionCursors[page + 1] = data.nextCursor
			state.collectionCursors.length = page + 2
			pageButtons(collectionsPager,
				page > 0 ? () => { if (generation === state.collectionGeneration && !state.collectionPending) loadCollections(false, page - 1) } : null,
				data.nextCursor ? () => { if (generation === state.collectionGeneration && !state.collectionPending) loadCollections(false, page + 1) } : null)
			collection.replaceChildren(...data.items.map((item) => chosenKind === 'card'
				? el('option', { value: item.boardId, textContent: item.title })
				: el('option', { value: item.calendarUri, textContent: item.name })))
			pickerStatus.textContent = data.items.length === 0
				? (chosenKind === 'card' ? t('mcp', 'You have no board.') : t('mcp', 'You have no calendar.')) : ''
		} catch (error) {
			if (generation !== state.collectionGeneration) return
			pickerStatus.textContent = refusal(error)
		} finally {
			if (generation === state.collectionGeneration) state.collectionPending = false
		}
	}
	function windowQuery() {
		const days = (Date.parse(to.value) - Date.parse(from.value)) / 86400000
		if (!(days > 0 && days <= MAX_WINDOW_DAYS)) return null
		return { from: from.value, to: to.value }
	}
	/** The native candidates of the chosen board or calendar, each with its two booleans. */
	async function search(reset = true, page = state.candidatePage) {
		if (!reset && state.candidatePending) return
		if (reset) { resetCandidates(); page = 1 }
		const generation = ++state.candidateGeneration
		const chosenKind = kind.value
		const chosenCollection = collection.value
		const revisions = { marks: state.marksRevision, references: state.referencesRevision }
		const cursor = state.candidateCursors[page - 1]
		if (!chosenCollection || (chosenKind === 'card' && page > 1 && typeof cursor !== 'string')) return
		const text = query.value.trim()
		if (text.length > 100) {
			pickerStatus.textContent = t('mcp', 'Search for at most 100 characters.')
			return
		}
		let params
		if (chosenKind === 'card') params = { boardId: chosenCollection, q: text, cursor }
		else {
			const range = windowQuery()
			if (range === null) {
				pickerStatus.textContent = t('mcp', 'Choose an end date after the start date, at most 90 days later.')
				return
			}
			params = { calendarUri: chosenCollection, q: text, page, ...range }
		}
		state.candidatePending = true
		candidatesPager.replaceChildren()
		pickerStatus.textContent = t('mcp', 'Loading…')
		try {
			const data = await call('GET', '/api/my/marks/candidates/' + chosenKind, null, params)
			if (generation !== state.candidateGeneration) return
			state.candidatePage = page
			candidates.replaceChildren(...data.items.map((item) => chosenKind === 'card' ? cardRow(item, revisions.marks) : eventRow(item, params, revisions)))
			state.candidateCursors[page] = data.nextCursor
			state.candidateCursors.length = page + 1
			const more = chosenKind === 'card' ? Boolean(data.nextCursor) : data.hasMore
			pageButtons(candidatesPager,
				page > 1 ? () => { if (generation === state.candidateGeneration && !state.candidatePending) search(false, page - 1) } : null,
				more ? () => { if (generation === state.candidateGeneration && !state.candidatePending) search(false, page + 1) } : null)
			pickerStatus.textContent = data.items.length === 0 ? t('mcp', 'Nothing found.') : ''
		} catch (error) {
			if (generation !== state.candidateGeneration) return
			candidates.replaceChildren()
			pickerStatus.textContent = refusal(error)
		} finally {
			if (generation === state.candidateGeneration) state.candidatePending = false
		}
	}
	/** Protected by the administrator: no button, the user cannot lift it. Already hidden: no button either. */
	function action(item, mark, revision) {
		if (item.protectedByAdministrator) return el('span', { className: 'mcp-badge', textContent: t('mcp', 'Protected by the administrator') })
		if (item.markedByYou) return el('span', { className: 'mcp-badge', textContent: t('mcp', 'Hidden by you') })
		if (revision === null) return el('span', { textContent: t('mcp', 'Your marks cannot be read right now. Try again later.') })
		return button(t('mcp', 'Hide from my MCP clients'), mark, true)
	}
	function cardRow(item, revision) {
		return el('li', {}, [
			el('span', { textContent: item.title + (item.stackTitle ? ' · ' + item.stackTitle : '') }),
			action(item, () => write('POST', '/api/my/marks', { expectedRevision: revision, kind: 'card', cardId: item.cardId }), revision),
		])
	}
	function eventRow(item, params, revisions) {
		const selection = { calendarUri: params.calendarUri, objectUri: item.objectUri, uid: item.uid, from: params.from, to: params.to, page: params.page }
		const occurrences = el('ul', { className: 'mcp-my-marks-occurrences' })
		const children = [
			el('span', { textContent: item.title + ' · ' + item.start }),
			action(item, () => write('POST', '/api/my/marks', { expectedRevision: revisions.marks, kind: 'event', ...selection }), revisions.marks),
		]
		if (item.recurring) children.push(button(t('mcp', 'Show occurrences'), () => loadOccurrences(selection, occurrences, 1, revisions)), occurrences)
		return el('li', {}, children)
	}
	/** The occurrences of one series, from its exact native selection. */
	async function loadOccurrences(source, target, page, revisions) {
		if (occurrenceRequests.get(target)?.pending) return
		const request = { pending: true }
		occurrenceRequests.set(target, request)
		const selection = { ...source, page }
		target.replaceChildren(el('li', { textContent: t('mcp', 'Loading…') }))
		try {
			const data = await call('GET', '/api/my/marks/candidates/occurrence', null, selection)
			if (occurrenceRequests.get(target) !== request) return
			target.replaceChildren(...data.items.map((item) => el('li', {}, [
				el('span', { textContent: item.title + ' · ' + item.start }),
				action(item, () => write('POST', '/api/my/marks', { expectedRevision: revisions.marks, kind: 'occurrence', ...selection, rid: item.rid }), revisions.marks),
				...(revisions.references === null ? [] : [button(t('mcp', 'Generate a protection reference for the administrator'), () => issue({ ...selection, rid: item.rid }, revisions.references))]),
			])))
			if (data.items.length === 0) target.replaceChildren(el('li', { textContent: t('mcp', 'Nothing found.') }))
			const navigation = el('li', { className: 'mcp-my-marks-occurrence-pager' })
			pageButtons(navigation,
				page > 1 ? () => { if (occurrenceRequests.get(target) === request && !request.pending) loadOccurrences(source, target, page - 1, revisions) } : null,
				data.hasMore ? () => { if (occurrenceRequests.get(target) === request && !request.pending) loadOccurrences(source, target, page + 1, revisions) } : null)
			target.append(navigation)
		} catch (error) {
			if (occurrenceRequests.get(target) !== request) return
			target.replaceChildren(el('li', { textContent: refusal(error) }))
		} finally {
			if (occurrenceRequests.get(target) === request) request.pending = false
		}
	}

	/** One reference, only on the user's explicit click, for the occurrence just selected natively. */
	async function issue(selection, revision) {
		if (revision === null) {
			issued.textContent = t('mcp', 'Your protection references cannot be read right now. Try again later.')
			return
		}
		try {
			const data = await call('POST', '/api/my/marks/references', { expectedRevision: revision, ...selection })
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
	async function loadReferences(page = state.referencesPage) {
		const generation = ++state.referencesGeneration
		referencesStatus.textContent = t('mcp', 'Loading…')
		referencesPager.replaceChildren()
		try {
			const data = await call('GET', '/api/my/marks/references', null, { page })
			if (generation !== state.referencesGeneration) return
			state.referencesPage = page
			state.referencesRevision = data.revision
			referencesList.replaceChildren(...data.items.map((item) => el('li', {}, [
				el('code', { textContent: item.reference }),
				el('span', { textContent: ' ' + t('mcp', 'Valid until {date}.', { date: when(item.expiresAt) }) }),
				button(t('mcp', 'Revoke'), () => revoke(item.reference, data.revision)),
			])))
			referencesStatus.textContent = data.items.length === 0 ? t('mcp', 'You have no reference waiting for the administrator.') : ''
			pageButtons(referencesPager,
				page > 1 ? () => { if (generation === state.referencesGeneration) loadReferences(page - 1) } : null,
				data.hasMore ? () => { if (generation === state.referencesGeneration) loadReferences(page + 1) } : null)
			return data
		} catch (error) {
			if (generation !== state.referencesGeneration) return
			state.referencesRevision = null
			referencesList.replaceChildren()
			referencesPager.replaceChildren()
			referencesStatus.textContent = t('mcp', 'Your protection references cannot be read right now. Try again later.')
		}
	}
	async function revoke(reference, revision) {
		try {
			await call('DELETE', '/api/my/marks/references/' + encodeURIComponent(reference), { expectedRevision: revision })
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
