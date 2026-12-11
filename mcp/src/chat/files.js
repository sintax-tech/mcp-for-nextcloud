/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

;(function () {
	'use strict'

	const element = (name) => document.getElementById('mcp-files-' + name)
	const dictionary = JSON.parse(document.getElementById('mcp-translations').textContent)
	const branding = JSON.parse(document.getElementById('mcp-branding').textContent)
	const screenPageSize = 8
	const folderPageSize = 25
	const history = []
	let page
	let screenOffset = 0
	let translate = (text) => text
	let loading = true
	let awaitingInitial = true
	let initialPath = '/'
	let needsFolderPage = false
	let initialTimeout
	let connected = false
	let canBrowse = false
	let canMessage = false
	let pending
	let status = 'Loading files…'
	let preview
	const failListing = () => {
		status = 'Could not load files.'
		controls()
	}
	const bridge = createMcpAppBridge({
		name: 'MCP for Cloud files',
		version: '1',
		tools: ['files_list', 'files_search', 'files_read', 'files_image_view'],
		onContext(context) {
			translate = applyMcpAppContext(context, dictionary)
			applyMcpBranding(branding)
			draw()
		},
		onInput(args) {
			if (awaitingInitial && typeof args?.path === 'string') initialPath = args.path
		},
		onResult(result) {
			if (!awaitingInitial) return
			finishInitial()
			const text = result?.content?.[0]?.text
			if (!result?.isError && !result?.structuredContent?.filesBrowser && typeof text === 'string' && text.trimStart().startsWith('[')) {
				needsFolderPage = true
				loadInitialFolder()
				return
			}
			try {
				showPage(mcpFilesPage(result))
			} catch {
				failListing()
			}
		},
		onCancel() {
			if (awaitingInitial) {
				finishInitial()
				failListing()
			} else if (pending) {
				const { fail } = pending
				pending = undefined
				fail()
				controls()
			}
		},
	})
	function finishInitial() {
		awaitingInitial = false
		loading = false
		window.clearTimeout(initialTimeout)
	}

	function loadInitialFolder() {
		if (!connected || !needsFolderPage) return
		needsFolderPage = false
		if (canBrowse) {
			browse('files_list', { path: initialPath, limit: folderPageSize })
		} else {
			status = 'See the file list in the chat.'
			controls()
		}
	}

	function draw() {
		const locale = document.documentElement.lang
		const shown = page?.entries.slice(screenOffset, screenOffset + screenPageSize) ?? []
		const rows = shown.map((file) => mcpFileRow(element('row'), file, page.kind !== 'folder', locale, open))
		element('entries').replaceChildren(...rows)
		const start = (page?.offset ?? 0) + screenOffset
		const number = new Intl.NumberFormat(locale)
		element('range').textContent = shown.length === 0 ? '' : number.format(start + 1) + '–' + number.format(start + shown.length)
		drawTrail()
		controls()
	}

	/** Render each current path ancestor as a read-only folder navigation action. */
	function drawTrail() {
		const path = preview?.file.path ?? page?.path ?? '/'
		const parts = path.split('/').filter(Boolean)
		const ancestors = parts.slice(0, -1)
		mcpFileTrail(element('trail'), ancestors, (destination) => {
			if (!pending && preview && page?.kind === 'folder' && page.path === destination) closePreview()
			else folder(destination, 0, folderPageSize, { forward: true })
		})
		const location = element('location')
		location.textContent = page?.kind === 'search' && !preview
			? translate('Search results') + ' · ' + page.query
			: parts.at(-1) ?? ''
		location.dataset.separator = String(parts.length > 0)
		location.setAttribute('aria-current', 'location')
		const folderName = page?.kind === 'folder' ? page.path.split('/').filter(Boolean).at(-1) : ''
		element('query').placeholder = folderName
			? translate('Search in {folder}').replace('{folder}', () => folderName)
			: translate('Find files')
	}

	function controls() {
		const browsing = canBrowse && !pending && !loading
		const previous = screenOffset > 0 || page?.offset > 0
		const next = screenOffset + screenPageSize < (page?.entries.length ?? 0) || nextMcpFilesOffset(page) !== null
		element('search').hidden = !!preview || (connected && !canBrowse)
		element('query').disabled = element('submit').disabled = !browsing
		element('back').hidden = !!preview || history.length === 0
		element('back').disabled = !browsing
		element('root').disabled = !browsing || (!preview && page?.kind === 'folder' && page.path === '/' && page.offset === 0)
		element('previous').disabled = !!pending || !previous || (screenOffset === 0 && !canBrowse)
		element('next').disabled = !!pending || !next || (screenOffset + screenPageSize >= (page?.entries.length ?? 0) && !canBrowse)
		for (const button of element('trail').querySelectorAll('button')) {
			button.disabled = !browsing
		}
		element('pages').hidden = !!preview || !page || page.entries.length === 0
		element('entries').hidden = !!preview
		element('status').textContent = preview ? '' : translate(status)
		for (const button of element('entries').querySelectorAll('button')) {
			button.disabled = loading || !connected || !!pending || (button.dataset.kind === 'folder' && !canBrowse)
		}
		drawPreview()
	}

	function drawPreview() {
		element('preview').hidden = !preview
		const image = element('image')
		const text = element('text')
		const source = preview?.image
		image.hidden = !source
		if (source && image.getAttribute('src') !== source) image.setAttribute('src', source)
		if (!source) image.removeAttribute('src')
		image.alt = preview?.file.name ?? ''
		text.hidden = !preview?.text
		text.textContent = preview?.text ?? ''
		if (!preview) return
		element('preview-name').textContent = preview.file.name
		element('preview-details').textContent = mcpFileDetails(preview.file, document.documentElement.lang)
		element('preview-status').textContent = translate(preview.status)
		element('preview-status').dataset.sent = String(preview.selected)
		element('select').disabled = !connected || !!pending || preview.selected || !/^[1-9]\d*$/.test(preview.file.id)
		element('close').disabled = !!pending
	}

	function showPage(next, offset = 0) {
		page = next
		screenOffset = offset
		preview = undefined
		status = page.entries.length === 0 ? 'No files found.' : ''
		if (page.truncated) status = 'This tree reached its result limit. Open a folder to see its contents.'
		draw()
	}

	/** Serializes actions and ignores responses after tool-cancelled. */
	async function run(task, done, fail) {
		if (pending) return
		const attempt = { fail }
		pending = attempt
		controls()
		try {
			const result = await task(() => pending === attempt)
			if (pending === attempt) done(result)
		} catch {
			if (pending === attempt) fail()
		} finally {
			if (pending === attempt) {
				pending = undefined
				controls()
			}
		}
	}

	function browse(tool, args, { forward = false, back = false, offset = 0, last = false } = {}) {
		if (!canBrowse || loading || pending) return
		finishInitial()
		status = 'Loading files…'
		run(() => bridge.callTool(tool, args), (result) => {
			const next = mcpFilesPage(result)
			if (forward && page) history.push({ page, screenOffset })
			if (back) history.pop()
			const lastScreen = screenPageSize * Math.floor(Math.max(0, next.entries.length - 1) / screenPageSize)
			showPage(next, last ? lastScreen : Math.min(offset, lastScreen))
			element('location').focus()
		}, failListing)
	}
	function folder(path, offset = 0, limit = folderPageSize, options) {
		browse('files_list', { path, offset, limit }, options)
	}

	function flip(direction) {
		const nextScreen = screenOffset + screenPageSize * direction
		const nextPage = nextMcpFilesOffset(page)
		if (nextScreen >= 0 && nextScreen < page.entries.length) {
			showPage(page, nextScreen)
			element('location').focus()
		} else if (direction === 1 && nextPage !== null) {
			folder(page.path, nextPage, page.limit)
		} else if (direction === -1 && page.offset > 0) {
			const limit = Math.min(page.limit, page.offset)
			folder(page.path, Math.max(0, page.offset - limit), limit, { last: true })
		}
	}

	function open(file, button) {
		if (!connected || pending) return
		if (file.isDir) {
			folder(file.path, 0, folderPageSize, { forward: true })
			return
		}
		preview = { file, button, status: 'Loading preview…', selected: false }
		drawTrail()
		if (canBrowse) {
			const image = file.mime?.startsWith('image/')
			run(() => image ? bridge.callTool('files_image_view', { path: file.path, max_size: 768 })
				: bridge.callTool('files_read', { path: file.path }),
			(result) => Object.assign(preview, mcpFilePreview(result, image)),
			() => { preview.status = 'Preview unavailable.' })
		} else {
			preview.status = 'Preview unavailable.'
			controls()
		}
		element('preview-name').focus()
	}

	element('search').addEventListener('submit', (event) => {
		event.preventDefault()
		const query = element('query').value
		if (!pending && query.trim()) browse('files_search', { query }, { forward: true })
	})
	element('root').addEventListener('click', () => {
		if (preview && page?.kind === 'folder' && page.path === '/') closePreview()
		else folder('/', 0, folderPageSize, { forward: true })
	})
	element('back').addEventListener('click', () => {
		const back = history.at(-1)
		if (back.page.kind === 'folder') {
			folder(back.page.path, back.page.offset, back.page.limit, { back: true, offset: back.screenOffset })
		} else {
			history.pop()
			showPage(back.page, back.screenOffset)
			element('location').focus()
		}
	})
	element('previous').addEventListener('click', () => flip(-1))
	element('next').addEventListener('click', () => flip(1))
	function closePreview() {
		const { file, button } = preview
		preview = undefined
		drawTrail()
		controls()
		if (button.isConnected) button.focus()
		else (element('entries').querySelectorAll('button')[page.entries.slice(screenOffset).indexOf(file)] ?? element('location')).focus()
	}
	element('close').addEventListener('click', closePreview)
	element('select').addEventListener('click', () => {
		const { path, id } = preview.file
		preview.status = 'Adding file to the chat…'
		run((isCurrent) => shareMcpFile(bridge, { path, id }, translate, isCurrent, canMessage), (message) => {
			preview.selected = true
			preview.status = message
		}, () => { preview.status = 'Could not select this file for the chat.' })
		element('preview-status').focus()
	})
	applyMcpBranding(branding)
	bridge.connect().then((capabilities) => {
		connected = true
		canBrowse = !!capabilities?.serverTools
		canMessage = !!capabilities?.message?.text
		if (awaitingInitial) initialTimeout = window.setTimeout(() => {
			loading = false
			status = 'See the file list in the chat.'
			controls()
		}, 10000)
		loadInitialFolder()
		controls()
	}).catch(() => {
		finishInitial()
		failListing()
	})
})()
