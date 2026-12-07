/* shared/connections.js */
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * Active OAuth connections of the MCP app. This fragment is part of both generated bundles, js/mcp-admin.js and
 * js/mcp-personal.js, which the PHP builder joins from src/admin.manifest and src/settings.manifest.
 * The admin page lists every user (GET/DELETE /apps/mcp/api/connections) and the personal page only the signed-in
 * user (GET/DELETE /apps/mcp/api/my/connections); the root element's data-scope ("admin" or "personal") picks the
 * API and the columns. Plain browser JavaScript that runs as written, without module syntax;
 * strings go through t('mcp', …) for translation.
 */
(function () {
	'use strict'

	const root = document.getElementById('mcp-connections')
	if (!root) {
		return
	}

	const admin = root.dataset.scope === 'admin'
	const base = admin ? '/api/connections' : '/api/my/connections'
	const state = { search: '', page: 1, data: null }
	const table = document.getElementById('mcp-connections-table')
	const searchInput = document.getElementById('mcp-connections-search')
	const prevButton = document.getElementById('mcp-connections-prev')
	const nextButton = document.getElementById('mcp-connections-next')
	const pageInfo = document.getElementById('mcp-connections-page-info')
	const status = document.getElementById('mcp-connections-status')
	const connectionsCount = document.getElementById('mcp-count-connections')
	// t() escapes variables as HTML by default; the confirm dialog and the status region take plain text, where
	// that would show "D&#039;Avila". Never pass this for a result that is inserted as HTML.
	const PLAIN_TEXT = { escape: false }

	/**
	 * @param {string} method HTTP method
	 * @param {string} path path below /apps/mcp
	 * @return {Promise<object>} decoded JSON response
	 */
	async function api(method, path) {
		const response = await fetch(OC.generateUrl('/apps/mcp' + path), {
			method,
			headers: { Accept: 'application/json', requesttoken: OC.requestToken },
		})
		if (!response.ok) {
			throw new Error(String(response.status))
		}
		return response.json()
	}

	/** @param {string} message error shown to the user */
	function notifyError(message) {
		// The old notification global is gone since Nextcloud 34 and OCP.Toast is deprecated, so without it the message goes to the
		// list's own live region instead of being lost.
		if (window.OCP && OCP.Toast) {
			OCP.Toast.error(message)
		} else {
			status.textContent = message
		}
	}

	/**
	 * @param {string} tag element name
	 * @param {object} [props] properties to assign
	 * @param {Array<Node|string>} [children] child nodes or text
	 * @return {HTMLElement}
	 */
	function el(tag, props, children) {
		const node = document.createElement(tag)
		Object.assign(node, props || {})
		for (const child of children || []) {
			node.append(child)
		}
		return node
	}

	/**
	 * @param {number} seconds Unix time
	 * @return {string} date and time in the user's locale
	 */
	function when(seconds) {
		const locale = (document.documentElement.dataset.locale || '').replace('_', '-') || undefined
		try {
			return new Date(seconds * 1000).toLocaleString(locale, { dateStyle: 'medium', timeStyle: 'short' })
		} catch (e) {
			return new Date(seconds * 1000).toLocaleString()
		}
	}

	/**
	 * @param {object} client client of a connection from the API
	 * @return {string} what people call it: the host, a fixed label for the native client, or the name the administrator
	 *     gave a self-hosted client
	 */
	function clientName(client) {
		if (client.kind === 'native') {
			return t('mcp', 'Local program (native client)')
		}
		if (client.kind === 'custom') {
			return client.name || t('mcp', 'Self-hosted client')
		}
		return client.host
	}

	/**
	 * @param {object} client client of a connection from the API
	 * @return {HTMLElement} its name, with the full client_id as tooltip
	 */
	function clientCell(client) {
		return el('td', { title: client.id, textContent: clientName(client) })
	}

	/** @param {{counts?: {connections?: number}}} result DELETE response; refreshes the Status card when it carries the new total */
	function updateCounts(result) {
		if (connectionsCount && result && result.counts && Number.isInteger(result.counts.connections)) {
			connectionsCount.textContent = String(result.counts.connections)
		}
	}

	/** @param {string} text message for the screen reader status region */
	function say(text) {
		if (status) {
			status.textContent = text
		}
	}

	/** Reads the current page and re-renders the table; a failure is shown in the table with a retry. */
	async function load() {
		table.setAttribute('aria-busy', 'true')
		const query = new URLSearchParams({ page: String(state.page) })
		if (admin) {
			query.set('search', state.search)
		}
		try {
			state.data = await api('GET', base + '?' + query.toString())
			if (state.data.connections.length === 0 && state.page > 1) {
				// The last row of the last page was revoked: show the previous page instead of an empty one.
				state.page -= 1
				await load()
				return
			}
			render()
		} catch (e) {
			const retry = el('button', { type: 'button', textContent: t('mcp', 'Retry'), onclick: load })
			table.tBodies[0].replaceChildren(el('tr', {}, [el('td', { colSpan: admin ? 5 : 4, className: 'mcp-empty mcp-load-error' },
				[t('mcp', 'Could not load the connections.'), ' ', retry])]))
		} finally {
			table.setAttribute('aria-busy', 'false')
		}
	}

	/** Renders the rows and the pager from state.data. */
	function render() {
		const data = state.data
		const rows = data.connections.map((connection) => {
			const cells = []
			if (admin) {
				cells.push(el('th', { scope: 'row' }, [
					el('span', { className: 'mcp-name', textContent: connection.displayName }),
					el('span', { className: 'mcp-uid', textContent: connection.uid }),
				]))
			}
			cells.push(clientCell(connection.client))
			cells.push(el('td', { textContent: when(connection.createdAt) }))
			cells.push(el('td', { textContent: when(connection.expiresAt) }))
			// Every row has the same visible button text, so the accessible name says which connection it revokes.
			const client = clientName(connection.client)
			const actions = el('td', { className: 'mcp-actions' }, [el('button', {
				type: 'button',
				textContent: t('mcp', 'Revoke'),
				onclick: () => revoke(connection),
			})])
			actions.firstChild.setAttribute('aria-label', admin
				? t('mcp', 'Revoke {client} for {user}', { client, user: connection.displayName }, undefined, PLAIN_TEXT)
				: t('mcp', 'Revoke {client}', { client }, undefined, PLAIN_TEXT))
			if (admin) {
				const all = el('button', {
					type: 'button',
					textContent: t('mcp', 'Revoke all of this user'),
					onclick: () => revokeUser(connection),
				})
				all.setAttribute('aria-label', t('mcp', 'Revoke all connections of {user}', { user: connection.displayName }, undefined, PLAIN_TEXT))
				actions.append(' ', all)
			}
			cells.push(actions)
			return el('tr', {}, cells)
		})
		if (rows.length === 0) {
			const text = admin
				? (state.search === '' ? t('mcp', 'No active connections.') : t('mcp', 'No connection matches the search.'))
				: t('mcp', 'You have no active connections.')
			rows.push(el('tr', {}, [el('td', { colSpan: admin ? 5 : 4, className: 'mcp-empty', textContent: text })]))
		}
		table.tBodies[0].replaceChildren(...rows)
		prevButton.disabled = data.page <= 1
		nextButton.disabled = !data.hasMore
		pageInfo.textContent = t('mcp', 'Page {page}', { page: data.page })
	}

	/** @param {object} connection row from the API */
	async function revoke(connection) {
		const name = clientName(connection.client)
		const question = admin
			? t('mcp', 'Revoke the connection of {user} through {client}? The client is signed out at once.', { user: connection.displayName, client: name }, undefined, PLAIN_TEXT)
			: t('mcp', 'Revoke the connection through {client}? The client is signed out at once.', { client: name }, undefined, PLAIN_TEXT)
		if (!window.confirm(question)) {
			return
		}
		try {
			updateCounts(await api('DELETE', base + '/' + encodeURIComponent(String(connection.id))))
			say(t('mcp', 'Connection revoked.'))
		} catch (e) {
			notifyError(t('mcp', 'Could not revoke the connection.'))
		}
		await load()
	}

	/** @param {object} connection any row of the user whose connections are revoked */
	async function revokeUser(connection) {
		if (!window.confirm(t('mcp', 'Revoke every connection of {user}? Their clients are signed out at once; the user can sign in again.', { user: connection.displayName }, undefined, PLAIN_TEXT))) {
			return
		}
		try {
			updateCounts(await api('DELETE', '/api/connections/users/' + encodeURIComponent(connection.uid)))
			say(t('mcp', 'Connections of {user} revoked.', { user: connection.displayName }, undefined, PLAIN_TEXT))
		} catch (e) {
			notifyError(t('mcp', 'Could not revoke the connections of {user}.', { user: connection.displayName }))
		}
		state.page = 1
		await load()
	}

	if (searchInput) {
		let timer = null
		searchInput.addEventListener('input', () => {
			clearTimeout(timer)
			timer = setTimeout(() => {
				state.search = searchInput.value.trim()
				state.page = 1
				load()
			}, 300)
		})
	}
	prevButton.addEventListener('click', () => {
		state.page = Math.max(1, state.page - 1)
		load()
	})
	nextButton.addEventListener('click', () => {
		state.page += 1
		load()
	})

	load()
})();
;
/* settings/my-scope.js */
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * The user's own resource scope, read only (issue #4, B7; contracts B.6): for Files, Calendar, Tasks, Deck and Mail, whether the
 * MCP tools reach every resource or only the ones the administrator selected. GET /api/my/scope answers for the
 * signed-in user only. A scope that cannot be read is said so, never shown as unrestricted.
 */
(function () {
	'use strict'
	const status = document.getElementById('mcp-my-scope-status')
	const list = document.getElementById('mcp-my-scope-list')
	if (!status || !list) return

	function el(tag, props = {}, children = []) {
		const node = document.createElement(tag)
		Object.assign(node, props)
		node.append(...children)
		return node
	}
	function line(module, scope) {
		const names = scope.items.map((item) => item.found === false ? t('mcp', 'a resource that no longer exists') : (item.path || item.name))
		if (scope.mode !== 'restricted') {
			return { files: t('mcp', 'Files: every folder'), calendar: t('mcp', 'Calendar: every calendar'), tasks: t('mcp', 'Tasks: every task list'), deck: t('mcp', 'Deck: every board'), mail: t('mcp', 'Mail: every account'), tables: t('mcp', 'Tables: every table'), notes: t('mcp', 'Notes: every folder'), talk: t('mcp', 'Talk: every conversation') }[module]
		}
		if (names.length === 0) {
			return { files: t('mcp', 'Files: no folder'), calendar: t('mcp', 'Calendar: no calendar'), tasks: t('mcp', 'Tasks: no task list'), deck: t('mcp', 'Deck: no board'), mail: t('mcp', 'Mail: no account'), tables: t('mcp', 'Tables: no table'), notes: t('mcp', 'Notes: no folder'), talk: t('mcp', 'Talk: no conversation') }[module]
		}
		return { files: t('mcp', 'Files: only {names}', { names: names.join(', ') }, undefined, { escape: false }), calendar: t('mcp', 'Calendar: only {names}', { names: names.join(', ') }, undefined, { escape: false }), tasks: t('mcp', 'Tasks: only {names}', { names: names.join(', ') }, undefined, { escape: false }), deck: t('mcp', 'Deck: only {names}', { names: names.join(', ') }, undefined, { escape: false }), mail: t('mcp', 'Mail: only {names}', { names: names.join(', ') }, undefined, { escape: false }), tables: t('mcp', 'Tables: only {names}', { names: names.join(', ') }, undefined, { escape: false }), notes: t('mcp', 'Notes: only {names}', { names: names.join(', ') }, undefined, { escape: false }), talk: t('mcp', 'Talk: only {names}', { names: names.join(', ') }, undefined, { escape: false }) }[module]
	}

	async function load() {
		status.textContent = t('mcp', 'Loading…')
		try {
			const response = await fetch(OC.generateUrl('/apps/mcp/api/my/scope'), { headers: { Accept: 'application/json', requesttoken: OC.requestToken } })
			const data = await response.json().catch(() => ({}))
			if (!response.ok) throw new Error(String(response.status))
			list.replaceChildren(...['files', 'calendar', 'tasks', 'deck', 'mail', 'tables', 'notes', 'talk'].map((module) => el('li', { textContent: line(module, data.modules[module]) })))
			status.textContent = ''
		} catch (error) {
			list.replaceChildren()
			status.textContent = t('mcp', 'Your resource scope cannot be read right now. Try again later.')
		}
	}
	load()
})()
;
/* settings/my-marks-picker.js */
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
;
/* settings/my-marks.js */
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
	const state = { marksRevision: null, referencesRevision: null, marksGeneration: 0, referencesGeneration: 0, page: 1, receipt: null, referencesPage: 1, collectionPage: 0, collectionCursors: [null], candidatePage: 1, candidateCursors: [null], candidateGeneration: 0, collectionGeneration: 0, collectionPending: false, candidatePending: false }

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

	const { loadCollections, resetCandidates, search } = window.OCA.Mcp.personalMarksPicker({
		state, el, button, call, refusal, pageButtons, write, issue, kind, collection, query, from, to, dates, candidates, pickerStatus, collectionsPager, candidatesPager,
	})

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
