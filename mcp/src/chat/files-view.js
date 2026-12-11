/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: Pictogrammers
 * SPDX-License-Identifier: AGPL-3.0-or-later AND Apache-2.0
 */

// Material Design Icons: folder and file-document-outline (Pictogrammers, Apache-2.0).
const mcpFileIcons = {
	folder: 'M10,4H4C2.89,4 2,4.89 2,6V18A2,2 0 0,0 4,20H20A2,2 0 0,0 22,18V8C22,6.89 21.1,6 20,6H12L10,4Z',
	file: 'M6,2A2,2 0 0,0 4,4V20A2,2 0 0,0 6,22H18A2,2 0 0,0 20,20V8L14,2H6M6,4H13V9H18V20H6V4M8,12V14H16V12H8M8,16V18H13V16H8Z',
}
const mcpFileSizeUnits = [
	['gigabyte', 1024 ** 3], ['megabyte', 1024 ** 2], ['kilobyte', 1024], ['byte', 1],
]

/** Return a page made by the Files tools, or throw for an unavailable result. */
function mcpFilesPage(result) {
	const page = result?.structuredContent?.filesBrowser
	if (result?.isError || !['folder', 'search', 'tree'].includes(page?.kind) || !Array.isArray(page.entries)) {
		throw new Error('Files result unavailable')
	}
	return page
}

/** Return the server offset only when the Files listing advertises another page. */
function nextMcpFilesOffset(page) {
	return page?.hasMore === true && Number.isSafeInteger(page.nextOffset) ? page.nextOffset : null
}

/** Decode a Files preview into passive content that can be rendered in the sandbox. */
function mcpFilePreview(result, image) {
	if (result?.isError || !Array.isArray(result?.content)) return { status: 'Preview unavailable.' }
	if (image) {
		const block = result.content.find((item) => item?.type === 'image')
		if (['image/png', 'image/jpeg', 'image/webp', 'image/gif'].includes(block?.mimeType)
			&& typeof block.data === 'string' && /^[a-z0-9+/]+={0,2}$/i.test(block.data)) {
			return { image: 'data:' + block.mimeType + ';base64,' + block.data, status: 'Image preview' }
		}
	} else {
		const value = result.content.find((item) => item?.type === 'text')?.text
		if (typeof value === 'string' && value.trim() !== '') {
			const characters = [...value]
			const cut = characters.length > 2000 || result.structuredContent?.truncated === true
			return { text: characters.slice(0, 2000).join(''), status: cut ? 'Text excerpt' : 'Text preview' }
		}
	}
	return { status: 'Preview unavailable.' }
}

/** Format visible file metadata consistently in the list and preview. */
function mcpFileDetails(file, locale) {
	const details = []
	if (!file.isDir && Number.isFinite(file.size) && file.size >= 0) {
		const [unit, scale] = mcpFileSizeUnits.find(([, bytes]) => file.size >= bytes) ?? ['byte', 1]
		details.push(new Intl.NumberFormat(locale, { style: 'unit', unit, maximumFractionDigits: 1 }).format(file.size / scale))
	}
	const modified = new Date(file.mtime)
	if (Number.isFinite(modified.getTime())) {
		details.push(new Intl.DateTimeFormat(locale, {
			year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short',
		}).format(modified))
	}
	return details.join(' · ')
}

/** Build a keyboard-accessible row with the visible metadata and the original path. */
function mcpFileRow(template, file, showPath, locale, open) {
	const row = template.content.firstElementChild.cloneNode(true)
	const button = row.querySelector('button')
	button.dataset.kind = file.isDir ? 'folder' : 'file'
	row.querySelector('svg path').setAttribute('d', mcpFileIcons[file.isDir ? 'folder' : 'file'])
	row.querySelector('strong').textContent = file.name
	const path = row.querySelector('.path')
	path.hidden = !showPath
	path.textContent = file.path
	row.querySelector('.details').textContent = mcpFileDetails(file, locale)
	button.addEventListener('click', () => open(file, button))
	return row
}

/** Build native buttons for all ancestors while retaining their exact server paths. */
function mcpFileTrail(trail, ancestors, open) {
	trail.replaceChildren(...ancestors.map((name, index) => {
		const item = document.createElement('li')
		const button = document.createElement('button')
		button.type = 'button'
		button.textContent = name
		const destination = '/' + ancestors.slice(0, index + 1).join('/')
		button.addEventListener('click', () => open(destination))
		item.append(button)
		return item
	}))
}

/** Send the chosen path visibly when supported; retain the id in the legacy context fallback. */
async function shareMcpFile(bridge, file, translate, isCurrent, canMessage) {
	if (canMessage) {
		try {
			const text = translate('I selected the file {path}').replace('{path}', () => file.path)
			const response = await bridge.sendMessage([{ type: 'text', text }])
			if (!response?.isError) return 'Sent to the conversation.'
		} catch {
			// The host may refuse a message even when it advertises support.
		}
	}
	if (!isCurrent()) return
	const response = await bridge.updateModelContext({ structuredContent: { selected_file: file } })
	if (response?.isError) throw new Error('Context was rejected')
	return 'File selected for the chat.'
}
