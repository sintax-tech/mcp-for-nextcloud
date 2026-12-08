/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Native collection/candidate pagination and occurrence selection for the personal protection picker. */
window.OCA = window.OCA || {}
window.OCA.Mcp = window.OCA.Mcp || {}
window.OCA.Mcp.personalMarksPicker = function (context) {
	'use strict'
	const { state, el, button, call, refusal, pageButtons, write, issue, kind, collection, query, from, to, dates, candidates, pickerStatus, collectionsPager, candidatesPager } = context
	const MAX_WINDOW_DAYS = 90
	const occurrenceRequests = new WeakMap()
	function resetCandidates() {
		state.candidateGeneration++
		state.candidatePending = false
		state.candidatePage = 1
		state.candidateCursors = [null]
		candidates.replaceChildren()
		candidatesPager.replaceChildren()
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

	return { loadCollections, resetCandidates, search }
}
