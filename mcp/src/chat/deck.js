/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

(() => {
	const byId = (id) => document.getElementById(id)
	const dictionary = JSON.parse(byId('mcp-translations').textContent)
	const branding = JSON.parse(byId('mcp-branding').textContent)
	const overview = byId('deck-overview')
	const heading = byId('deck-board-name')
	const columns = byId('deck-columns')
	const selector = byId('deck-selector')
	const detail = byId('deck-detail')

	let translate = (key) => key
	let capabilities
	let boardId
	let boards = []
	let stacks = []
	let stacksTruncated = false
	let boardsTruncated = false
	let pages = new Map()
	let selected = null
	let initial
	let boardReady = false
	let hydrated = false
	let lastCard
	const actions = createMcpReadActions(render)
	const bridge = createMcpAppBridge({
		name: 'Nextcloud Deck',
		version: '1.7.1',
		tools: ['deck_list_boards', 'deck_list_stacks', 'deck_list_cards', 'deck_read_card'],
		onContext(context) {
			translate = applyMcpAppContext(context, dictionary)
			applyMcpBranding(branding)
			render()
		},
		onResult(result) {
			actions.reset()
			try {
				initial = mcpReadObject(result, 'deck')
				initialize(initial)
				if (capabilities?.serverTools) hydrate()
				else render()
			} catch {
				initial = null
				actions.reset('Could not complete this action.')
				render()
			}
		},
		onCancel() {
			hydrated = true
			actions.reset('Cancelled')
			render()
		},
	})

	function pageFrom(data) {
		if (data.mode !== 'cards' || !Array.isArray(data.cards)) throw new Error('Invalid card page')
		return { cards: data.cards.slice(0, mcpDeckPageSize), offset: data.offset,
			ended: data.cards.length === 0 || (data.cards.length <= mcpDeckPageSize && data.total !== null
				&& data.offset + data.cards.length >= data.total) }
	}

	function initialize(data) {
		boards = []
		boardsTruncated = false
		pages = new Map()
		stacks = []
		selected = null
		stacksTruncated = false
		hydrated = false
		boardReady = data.mode === 'stacks'
		boardId = data.boardId ?? data.card?.boardId
		if (data.mode === 'detail') {
			selected = data.card
		} else if (data.mode === 'stacks') {
			setStacks(data, boardId)
		} else {
			pages.set(data.stackId, pageFrom(data))
			stacks = [{ id: data.stackId, cardsCount: data.total }]
		}
	}

	function setStacks(data, id) {
		if (data.mode !== 'stacks' || data.boardId !== id || !Array.isArray(data.stacks)) throw new Error('Invalid board')
		stacks = data.stacks
		stacksTruncated = data.truncated
		boardReady = true
	}

	function render(focus = document.activeElement?.id) {
		const currentBoard = boards.find(({ id }) => id === boardId)
		overview.hidden = !initial || selected !== null
		detail.hidden = !initial || selected === null
		heading.textContent = currentBoard?.title ?? translate('Board')
		heading.style.setProperty('--deck-color', mcpReadColor(currentBoard?.color) ?? 'var(--mcp-accent)')
		selector.hidden = !capabilities?.serverTools || boards.length < 2
		selector.setAttribute('aria-disabled', String(actions.busy))
		const options = [...boards]
		if (boardId != null && !options.some(({ id }) => id === boardId)) options.unshift({ id: boardId, title: heading.textContent })
		selector.replaceChildren(...options.map(({ id, title }) => {
			const option = mcpReadNode('option', title)
			option.value = id
			return option
		}))
		selector.value = boardId
		const scroll = columns.scrollLeft
		const canRead = Boolean(capabilities?.serverTools)
		columns.replaceChildren(...stacks.map((stack) => deckColumn(stack, pages.get(stack.id), translate, canRead, changePage, choose)))
		if (stacks.length === 0 && !actions.busy) columns.append(mcpReadNode('p', translate('No lists'), 'mcp-muted'))
		if (stacksTruncated || boardsTruncated) columns.append(mcpReadNode('p', translate('Some lists or boards are not shown.'), 'mcp-muted'))
		columns.scrollLeft = scroll
		columns.setAttribute('aria-busy', String(actions.busy))
		if (selected) renderDetail(currentBoard)
		byId('deck-status').textContent = actions.status ? translate(actions.status) : ''
		const target = focus && byId(focus)
		if (target && !target.closest('[hidden]')) {
			const nextFocus = target.disabled ? target.parentElement.querySelector('button:not(:disabled)') : target
			nextFocus?.focus({ preventScroll: true })
		}
	}

	function renderDetail(board) {
		byId('deck-title').textContent = selected.title
		const trail = byId('deck-trail')
		const stack = stacks.find(({ id }) => id === selected.stackId)
		trail.replaceChildren(mcpReadNode('span', [board?.title, stack?.title].filter(Boolean).join(' › ')))
		byId('deck-detail-meta').replaceChildren(deckMetadata(selected, translate, true))
		byId('deck-description').textContent = selected.description || translate('No description')
		byId('deck-send').setAttribute('aria-disabled', String(actions.busy))
		byId('deck-back').hidden = !boardReady && (!capabilities?.serverTools || !boardId)
	}

	async function readPage(id, stack, offset) {
		const data = mcpReadObject(await bridge.callTool('deck_list_cards', { stackId: stack, limit: mcpDeckPageSize, offset }), 'deck')
		if (data.boardId !== id || data.stackId !== stack || data.offset !== offset) throw new Error('Mismatched page')
		return pageFrom(data)
	}

	async function startColumns(current) {
		const id = boardId
		for (const stack of stacks.slice(0, 3)) {
			if (!current() || id !== boardId) return
			if (pages.has(stack.id)) continue
			try {
				const page = await readPage(id, stack.id, 0)
				if (current()) pages.set(stack.id, page)
			} catch {
				// Leave the column available for an explicit load.
			}
		}
	}

	function hydrate() {
		if (!initial || hydrated) return
		hydrated = true
		actions.run(async (current) => {
			try {
				const result = mcpReadObject(await bridge.callTool('deck_list_boards'))
				if (!current()) return
				if (Array.isArray(result.boards)) boards = result.boards
				boardsTruncated = result.truncated === true
			} catch {
				// Cards and lists remain readable when the board picker is unavailable.
			}
			if (current() && !boardReady && Number.isSafeInteger(boardId)) {
				const data = mcpReadObject(await bridge.callTool('deck_list_stacks', { boardId }), 'deck')
				if (!current()) return
				setStacks(data, boardId)
			}
			if (!selected) await startColumns(current)
		})
	}

	function changePage(stack, offset, focus) {
		const nextFocus = focus.startsWith('deck-load-') ? 'deck-next-' + stack : focus
		actions.run(async (current) => {
			const page = await readPage(boardId, stack, offset)
			if (!current()) return
			const previous = pages.get(stack)
			if (offset > 0 && page.cards.length === 0 && previous && offset > previous.offset) {
				previous.ended = true
				return 'End of list'
			}
			pages.set(stack, page)
		}, nextFocus)
	}

	function choose(card) {
		actions.run(async (current) => {
			const data = mcpReadObject(await bridge.callTool('deck_read_card', { cardId: card.id }), 'deck')
			if (!current()) return
			if (data.mode !== 'detail' || data.card.id !== card.id || data.card.stackId !== card.stackId
				|| (data.card.boardId != null && data.card.boardId !== card.boardId)) throw new Error('Mismatched card')
			lastCard = card.id
			selected = { ...data.card, boardId: data.card.boardId ?? card.boardId }
		}, 'deck-title')
	}

	async function switchBoard(id, focus) {
		await actions.run(async (current) => {
			const data = mcpReadObject(await bridge.callTool('deck_list_stacks', { boardId: id }), 'deck')
			if (!current()) return
			setStacks(data, id)
			boardId = id
			pages = new Map()
			selected = null
			await startColumns(current)
		}, focus)
	}

	selector.addEventListener('change', () => {
		const next = Number(selector.value)
		if (!actions.busy && boards.some(({ id }) => id === next)) switchBoard(next, 'deck-selector')
		else selector.value = boardId
	})
	byId('deck-back').addEventListener('click', () => {
		if (actions.busy) return
		if (!boardReady) {
			switchBoard(boardId, 'deck-board-name')
			return
		}
		actions.reset()
		selected = null
		render(lastCard ? 'deck-card-' + lastCard : 'deck-board-name')
	})
	byId('deck-send').addEventListener('click', () => {
		if (!selected) return
		const card = selected
		const board = boards.find(({ id }) => id === card.boardId)?.title
		const key = board ? 'I chose the card “{title}” (#{id}) on {board}.' : 'I chose the card “{title}” (#{id}).'
		const message = deckText(translate, key, { title: card.title, id: card.id, board })
		actions.run((current) => shareMcpReadChoice(bridge, capabilities?.message?.text, current, message, {
			selected_card: { cardId: card.id, boardId: card.boardId, stackId: card.stackId, title: card.title },
		}), 'deck-send')
	})
	bridge.connect().then((host) => {
		capabilities = host
		if (capabilities?.serverTools) hydrate()
		render()
	}).catch(() => {
		actions.reset('Could not complete this action.')
		render()
	})
})()
