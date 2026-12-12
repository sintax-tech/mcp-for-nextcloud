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
	const titleNode = byId('talk-detail-title')
	const replyButton = byId('talk-reply')
	const summarizeButton = byId('talk-summarize')
	const feedbackNode = byId('talk-action-feedback')
	const footerNode = byId('talk-footer')

	let translate = (key) => key
	let capabilities
	let cancelled = false
	let inputArgs = null
	let mode = ''
	let conversations = []
	let listCursors = [null]
	let listLimit = mcpTalkDefaultPage
	let listPage = 0
	let listNextCursor = null
	let selected = null
	let messages = []
	let detailState = 'idle'
	let msgCursors = [null]
	let msgLimit = mcpTalkDefaultPage
	let msgPage = 0
	let msgNextCursor = null
	const reads = createMcpReadActions(render)
	const chatActions = createMcpTalkActions()

	const bridge = createMcpAppBridge({
		name: 'Nextcloud Talk',
		version: '1.7.1',
		tools: ['talk_list_unread', 'talk_read_unread', 'talk_read_messages'],
		onContext(context) {
			if (chatActions.context(context.toolInfo)) stopReads('')
			translate = applyMcpAppContext(context, dictionary)
			applyMcpBranding(branding)
			render()
		},
		onInput(args) {
			cancelled = false
			inputArgs = args && typeof args === 'object' ? args : null
			previews.reset()
			chatActions.invalidate()
			clearView('')
		},
		onResult(result) {
			if (cancelled) return
			let data
			try {
				data = mcpReadObject(result, 'talk')
				if (!mcpTalkValidData(data)) throw new Error('Invalid Talk view data')
			} catch {
				previews.reset()
				chatActions.invalidate()
				clearView('Could not complete this action.')
				return
			}
			const resultState = chatActions.beginResult(data, mode !== '')
			if (resultState === 'ignore') return
			previews.reset()
			reads.reset()
			loadInitial(data, resultState === 'active' ? inputArgs : null)
			if (resultState === 'active') inputArgs = null
			render()
			if (resultState === 'active' && mode === 'unread') previews.schedule(conversations, Boolean(capabilities?.serverTools))
		},
		onCancel() {
			stopActive('Cancelled')
		},
		onTeardown() {
			stopActive('')
		},
	})
	const previews = createMcpTalkPreviews(bridge, render)

	function stopActive(status) {
		cancelled = true
		inputArgs = null
		stopReads(status)
		chatActions.invalidate()
		render()
	}

	function stopReads(status) {
		previews.cancel()
		if (detailState === 'loading') detailState = 'cancelled'
		reads.reset(status)
	}

	function clearView(status = '') {
		mode = ''
		conversations = []
		listCursors = [null]
		listLimit = mcpTalkDefaultPage
		listPage = 0
		listNextCursor = null
		selected = null
		messages = []
		detailState = 'idle'
		msgCursors = [null]
		msgLimit = mcpTalkDefaultPage
		msgPage = 0
		msgNextCursor = null
		reads.reset(status)
		chatActions.unbind()
		render()
	}

	function loadInitial(data, args) {
		const initialCursor = mcpTalkNextToken(args?.cursor)
		const initialLimit = args?.limit
		listCursors = [initialCursor]
		msgCursors = [initialCursor]
		listLimit = mcpTalkPageLimit(initialLimit, mcpTalkMaxListPage)
		msgLimit = mcpTalkPageLimit(initialLimit, mcpTalkMaxMessagePage)
		listPage = msgPage = 0
		listNextCursor = msgNextCursor = null
		if (data.mode === 'unread') {
			mode = 'unread'
			conversations = data.conversations
			listNextCursor = mcpTalkNextToken(data.nextCursor)
			selected = null
			messages = []
			detailState = 'idle'
			if (conversations.length === 0) reads.reset('No unread conversations.')
			return
		}
		mode = 'messages'
		conversations = []
		selected = { token: data.conversation.token, displayName: data.conversation.displayName ?? '' }
		messages = data.messages
		detailState = 'ready'
		msgNextCursor = mcpTalkNextToken(data.nextCursor)
		chatActions.bind(selected.token)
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
		let detailHint = false
		if (selected) {
			const name = mcpTalkLine(selected.displayName) || translate('Conversation')
			const headingKey = mode === 'messages' ? '{name} · unread messages' : '{name} · recent messages'
			titleNode.textContent = mcpTalkText(translate, headingKey, { name })
			mcpTalkRenderMessages(messagesNode, detailState, mode, messages, canRead, reads.busy, locale, translate)

			byId('talk-msg-pager').hidden = mode !== 'messages' || !canRead || (msgPage === 0 && msgNextCursor === null)
			byId('talk-msg-prev').disabled = reads.busy || msgPage === 0
			byId('talk-msg-next').disabled = reads.busy || msgNextCursor === null

			const showActions = detailState === 'ready' && canMessage && chatActions.available(translate)
			detailHint = detailState === 'ready' && !showActions
			byId('talk-actions').hidden = !showActions
			replyButton.disabled = summarizeButton.disabled = !showActions || !chatActions.enabled
			feedbackNode.textContent = showActions
				? (chatActions.feedback ? translate(chatActions.feedback) : '')
				: (detailHint ? translate('Ask in the chat to reply or summarize.') : '')
		} else {
			messagesNode.replaceChildren()
			byId('talk-msg-pager').hidden = true
			byId('talk-actions').hidden = true
			replyButton.disabled = summarizeButton.disabled = true
			feedbackNode.textContent = ''
		}

		footerNode.hidden = detailHint
		footerNode.textContent = translate(canMessage
			? 'Buttons send a visible request to the chat; sending in Talk goes through the confirmation plan.'
			: 'Ask in the chat to reply or summarize.')
		byId('talk-status').textContent = reads.status ? translate(reads.status) : ''
		mcpTalkRestoreFocus(focus, feedbackNode, titleNode)
	}

	function chooseConversation(conversation) {
		if (reads.busy) return
		previews.cancel()
		selected = { token: conversation.token, displayName: conversation.displayName ?? '' }
		messages = []
		chatActions.unbind()
		if (!capabilities?.serverTools) {
			detailState = 'no-tools'
			render('talk-detail-title')
			return
		}
		detailState = 'loading'
		reads.run(async (current) => {
			try {
				const payload = mcpReadObject(await bridge.callTool('talk_read_messages', {
					conversation_token: conversation.token,
					limit: mcpTalkDetailLimit,
				}))
				if (!current()) return
				if (!Array.isArray(payload.messages)) throw new Error('Invalid Talk messages')
				messages = payload.messages
				detailState = 'ready'
				chatActions.bind(conversation.token)
				previews.remember(conversation.token, messages.at(-1))
			} catch (error) {
				if (current()) {
					messages = []
					detailState = 'error'
					chatActions.unbind()
				}
				throw error
			}
		}, 'talk-detail-title')
	}

	function turnListPage(delta, focus) {
		const nextIndex = listPage + delta
		const cursor = delta > 0 ? listNextCursor : listCursors[nextIndex]
		if (!capabilities?.serverTools || reads.busy || nextIndex < 0 || (delta > 0 && !cursor)) return
		previews.cancel()
		reads.run(async (current) => {
			const args = cursor ? { cursor, limit: listLimit } : { limit: listLimit }
			const data = mcpReadObject(await bridge.callTool('talk_list_unread', args), 'talk')
			if (!current()) return
			if (data.mode !== 'unread' || !Array.isArray(data.conversations)) throw new Error('Invalid unread page')
			listPage = nextIndex
			listCursors[nextIndex] = cursor ?? null
			conversations = data.conversations
			listNextCursor = mcpTalkNextToken(data.nextCursor)
			selected = null
			messages = []
			detailState = 'idle'
			chatActions.unbind()
			if (!cancelled) previews.schedule(conversations, true)
			return conversations.length === 0 ? 'No unread conversations.' : ''
		}, focus)
	}

	function turnMessagesPage(delta, focus) {
		const nextIndex = msgPage + delta
		const cursor = delta > 0 ? msgNextCursor : msgCursors[nextIndex]
		if (mode !== 'messages' || !selected || !capabilities?.serverTools || reads.busy || nextIndex < 0 || (delta > 0 && !cursor)) return
		reads.run(async (current) => {
			const args = cursor
				? { conversation_token: selected.token, cursor, limit: msgLimit }
				: { conversation_token: selected.token, limit: msgLimit }
			const data = mcpReadObject(await bridge.callTool('talk_read_unread', args), 'talk')
			if (!current()) return
			if (data.mode !== 'messages' || data.conversation?.token !== selected.token || !Array.isArray(data.messages)) {
				throw new Error('Invalid unread messages page')
			}
			msgPage = nextIndex
			msgCursors[nextIndex] = cursor ?? null
			messages = data.messages
			msgNextCursor = mcpTalkNextToken(data.nextCursor)
		}, focus)
	}

	byId('talk-list-prev').addEventListener('click', () => turnListPage(-1, 'talk-list-prev'))
	byId('talk-list-next').addEventListener('click', () => turnListPage(1, 'talk-list-next'))
	byId('talk-msg-prev').addEventListener('click', () => turnMessagesPage(-1, 'talk-msg-prev'))
	byId('talk-msg-next').addEventListener('click', () => turnMessagesPage(1, 'talk-msg-next'))
	for (const [button, kind] of [[replyButton, 'reply'], [summarizeButton, 'summarize']]) {
		button.addEventListener('click', async (event) => {
			if (!capabilities?.message?.text || !selected || !chatActions.enabled || event?.isTrusted !== true) return
			const stillSelected = await chatActions.send(event, kind, bridge, translate, render)
			if (stillSelected && !button.disabled && document.activeElement === feedbackNode) {
				button.focus({ preventScroll: true })
			}
		})
	}

	applyMcpBranding(branding)
	bridge.connect().then((host) => {
		capabilities = host
		render()
		if (!cancelled && mode === 'unread' && !selected) previews.schedule(conversations, Boolean(capabilities?.serverTools))
	}).catch(() => {
		reads.reset('Could not complete this action.')
		render()
	})
})()
