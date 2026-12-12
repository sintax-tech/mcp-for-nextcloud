/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

;(() => {
	'use strict'

	const byId = (id) => document.getElementById(id)
	const dictionary = JSON.parse(byId('mcp-translations').textContent)
	const branding = JSON.parse(byId('mcp-branding').textContent)
	const listNode = byId('talk-conversations')
	const messagesNode = byId('talk-messages')
	const replyButton = byId('talk-reply')
	const summarizeButton = byId('talk-summarize')

	let translate = (key) => key
	let capabilities
	let mode = ''
	let conversations = []
	let listCursors = [null]
	let listPage = 0
	let listNextCursor = null
	let previews = new Map()
	let selected = null
	let messages = []
	let msgCursors = [null]
	let msgPage = 0
	let msgNextCursor = null
	let previewGen = 0
	let previewsStarted = false
	const reads = createMcpReadActions(render)
	const chatActions = createMcpTalkActions()

	const bridge = createMcpAppBridge({
		name: 'Nextcloud Talk',
		version: '1.7.1',
		tools: ['talk_list_unread', 'talk_read_unread', 'talk_read_messages'],
		onContext(context) {
			chatActions.context(context.toolInfo)
			translate = applyMcpAppContext(context, dictionary)
			applyMcpBranding(branding)
			render()
		},
		onResult(result) {
			previewGen++
			previewsStarted = false
			reads.reset()
			chatActions.clear()
			try {
				loadInitial(mcpReadObject(result, 'talk'))
				render()
				maybeLoadPreviews()
			} catch {
				resetView('Could not complete this action.')
			}
		},
		onCancel() {
			previewGen++
			previewsStarted = true
			reads.reset('Cancelled')
			chatActions.invalidate()
			render()
		},
		onTeardown() {
			previewGen++
			previewsStarted = true
			reads.reset()
			chatActions.invalidate()
			render()
		},
	})

	function resetView(status = '') {
		mode = ''
		conversations = []
		listCursors = [null]
		listPage = 0
		listNextCursor = null
		previews = new Map()
		selected = null
		messages = []
		msgCursors = [null]
		msgPage = 0
		msgNextCursor = null
		reads.reset(status)
		chatActions.clear()
		render()
	}

	function nextToken(value) {
		return typeof value === 'string' && value !== '' ? value : null
	}

	function loadInitial(data) {
		listCursors = [null]
		msgCursors = [null]
		listPage = msgPage = 0
		listNextCursor = msgNextCursor = null
		previews = new Map()
		if (data.mode === 'unread' && Array.isArray(data.conversations)) {
			mode = 'unread'
			conversations = data.conversations
			listNextCursor = nextToken(data.nextCursor)
			selected = null
			messages = []
			if (conversations.length === 0) reads.reset('No unread conversations.')
			return
		}
		if (data.mode === 'messages' && typeof data.conversation?.token === 'string' && Array.isArray(data.messages)) {
			mode = 'messages'
			conversations = []
			selected = { token: data.conversation.token, displayName: data.conversation.displayName ?? '' }
			messages = data.messages
			msgNextCursor = nextToken(data.nextCursor)
			chatActions.bind(selected.token)
			return
		}
		throw new Error('Invalid Talk view data')
	}

	function maybeLoadPreviews() {
		if (mode !== 'unread' || previewsStarted || !capabilities?.serverTools || conversations.length === 0) return
		previewsStarted = true
		const generation = ++previewGen
		const targets = conversations.slice(0, mcpTalkPreviewCap)
		;(async () => {
			for (const conversation of targets) {
				if (generation !== previewGen) return
				const token = conversation?.token
				if (typeof token !== 'string' || token === '' || previews.has(token)) continue
				try {
					const payload = mcpReadObject(await bridge.callTool('talk_read_messages', { conversation_token: token, limit: 1 }))
					if (generation !== previewGen) return
					const latest = Array.isArray(payload.messages) ? payload.messages.at(-1) : null
					if (latest) {
						previews.set(token, latest)
						render()
					}
				} catch {
					// Leave the row readable without a preview when a room cannot be sampled.
				}
			}
		})()
	}

	function render(focus = document.activeElement?.id) {
		const locale = document.documentElement.lang || 'en'
		const canRead = Boolean(capabilities?.serverTools)
		const canMessage = Boolean(capabilities?.message?.text)

		byId('talk-list-section').hidden = mode !== 'unread'
		if (mode === 'unread') {
			listNode.replaceChildren(...conversations.map((conversation) =>
				mcpTalkConversationRow(conversation, previews.get(conversation.token), selected?.token, locale, translate, chooseConversation)))
			listNode.setAttribute('aria-busy', String(reads.busy))
			byId('talk-list-pager').hidden = !canRead || (listPage === 0 && listNextCursor === null)
			byId('talk-list-prev').disabled = reads.busy || listPage === 0
			byId('talk-list-next').disabled = reads.busy || listNextCursor === null
		} else {
			listNode.replaceChildren()
			byId('talk-list-pager').hidden = true
		}

		byId('talk-detail').hidden = selected === null
		if (selected) {
			const name = mcpTalkLine(selected.displayName) || translate('Conversation')
			const headingKey = mode === 'messages' ? '{name} · unread messages' : '{name} · recent messages'
			byId('talk-detail-title').textContent = mcpTalkText(translate, headingKey, { name })
			if (messages.length > 0) {
				messagesNode.replaceChildren(...messages.map((item) => mcpTalkMessageItem(item, locale, translate)))
			} else if (!reads.busy) {
				const emptyKey = mode === 'unread' && !canRead
					? 'Messages are unavailable without tool access. Check the response in the chat.'
					: 'No messages to show.'
				messagesNode.replaceChildren(mcpReadNode('li', translate(emptyKey), 'mcp-muted'))
			}
			messagesNode.setAttribute('aria-busy', String(reads.busy))

			byId('talk-msg-pager').hidden = mode !== 'messages' || !canRead || (msgPage === 0 && msgNextCursor === null)
			byId('talk-msg-prev').disabled = reads.busy || msgPage === 0
			byId('talk-msg-next').disabled = reads.busy || msgNextCursor === null

			const showActions = canMessage && chatActions.available(translate)
			byId('talk-actions').hidden = !showActions
			replyButton.disabled = summarizeButton.disabled = !showActions || !chatActions.enabled
			byId('talk-action-feedback').textContent = showActions && chatActions.feedback ? translate(chatActions.feedback) : ''
		} else {
			messagesNode.replaceChildren()
			byId('talk-msg-pager').hidden = true
			byId('talk-actions').hidden = true
			byId('talk-action-feedback').textContent = ''
		}

		byId('talk-status').textContent = reads.status ? translate(reads.status) : ''
		const target = focus && byId(focus)
		if (target && !target.closest('[hidden]')) {
			const nextFocus = target.disabled ? target.parentElement?.querySelector('button:not(:disabled)') : target
			nextFocus?.focus({ preventScroll: true })
		}
	}

	function chooseConversation(conversation) {
		if (reads.busy) return
		previewGen++
		selected = { token: conversation.token, displayName: conversation.displayName ?? '' }
		messages = []
		chatActions.bind(conversation.token)
		if (!capabilities?.serverTools) {
			render('talk-detail-title')
			return
		}
		reads.run(async (current) => {
			const payload = mcpReadObject(await bridge.callTool('talk_read_messages', {
				conversation_token: conversation.token,
				limit: mcpTalkDetailLimit,
			}))
			if (!current()) return
			if (!Array.isArray(payload.messages)) throw new Error('Invalid Talk messages')
			messages = payload.messages
			const latest = messages.at(-1)
			if (latest) previews.set(conversation.token, latest)
		}, 'talk-detail-title')
	}

	function turnListPage(delta, focus) {
		const nextIndex = listPage + delta
		const cursor = delta > 0 ? listNextCursor : listCursors[nextIndex]
		if (!capabilities?.serverTools || reads.busy || nextIndex < 0 || (delta > 0 && !cursor)) return
		previewGen++
		previewsStarted = false
		let loaded = false
		reads.run(async (current) => {
			const args = cursor ? { cursor, limit: mcpTalkPreviewCap } : { limit: mcpTalkPreviewCap }
			const data = mcpReadObject(await bridge.callTool('talk_list_unread', args), 'talk')
			if (!current()) return
			if (data.mode !== 'unread' || !Array.isArray(data.conversations)) throw new Error('Invalid unread page')
			listPage = nextIndex
			listCursors[nextIndex] = cursor ?? null
			conversations = data.conversations
			listNextCursor = nextToken(data.nextCursor)
			selected = null
			messages = []
			chatActions.clear()
			loaded = true
			return conversations.length === 0 ? 'No unread conversations.' : ''
		}, focus).then(() => { if (loaded) maybeLoadPreviews() })
	}

	function turnMessagesPage(delta, focus) {
		const nextIndex = msgPage + delta
		const cursor = delta > 0 ? msgNextCursor : msgCursors[nextIndex]
		if (mode !== 'messages' || !selected || !capabilities?.serverTools || reads.busy || nextIndex < 0 || (delta > 0 && !cursor)) return
		reads.run(async (current) => {
			const args = cursor
				? { conversation_token: selected.token, cursor, limit: mcpTalkDetailLimit }
				: { conversation_token: selected.token, limit: mcpTalkDetailLimit }
			const data = mcpReadObject(await bridge.callTool('talk_read_unread', args), 'talk')
			if (!current()) return
			if (data.mode !== 'messages' || !Array.isArray(data.messages)) throw new Error('Invalid unread messages page')
			msgPage = nextIndex
			msgCursors[nextIndex] = cursor ?? null
			messages = data.messages
			msgNextCursor = nextToken(data.nextCursor)
		}, focus)
	}

	byId('talk-list-prev').addEventListener('click', () => turnListPage(-1, 'talk-list-prev'))
	byId('talk-list-next').addEventListener('click', () => turnListPage(1, 'talk-list-next'))
	byId('talk-msg-prev').addEventListener('click', () => turnMessagesPage(-1, 'talk-msg-prev'))
	byId('talk-msg-next').addEventListener('click', () => turnMessagesPage(1, 'talk-msg-next'))
	for (const [button, kind] of [[replyButton, 'reply'], [summarizeButton, 'summarize']]) {
		button.addEventListener('click', async (event) => {
			if (!capabilities?.message?.text || !selected || !chatActions.enabled || event?.isTrusted !== true) return
			const tokenAtClick = selected.token
			await chatActions.send(event, kind, bridge, translate, render)
			if (selected?.token === tokenAtClick && !button.disabled) button.focus({ preventScroll: true })
		})
	}

	applyMcpBranding(branding)
	bridge.connect().then((host) => {
		capabilities = host
		render()
		maybeLoadPreviews()
	}).catch(() => {
		reads.reset('Could not complete this action.')
		render()
	})
})()
