/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const mcpMailListTool = 'mail_list_messages'
const mcpMailSearchTool = 'mail_search_messages'
const mcpMailReadTool = 'mail_read_message'
const mcpMailUnsafeTarget = /[\p{C}\p{Zl}\p{Zp}\uFFFD]/u

/** @param {unknown} id message or mailbox identifier @return {boolean} whether the tool can use it exactly */
function mcpMailId(id) {
	return Number.isSafeInteger(id) && id > 0
}

/** @param {unknown} id attachment identifier @return {boolean} whether it is a bounded MIME part number */
function mcpMailPartId(id) {
	return typeof id === 'string' && id.length <= 64 && !mcpMailUnsafeTarget.test(id)
		&& /^[1-9][0-9]{0,3}(\.[1-9][0-9]{0,3}){0,15}$/u.test(id)
}

/** @param {object} result tool response @return {object|null} admitted card for a successful read */
function mcpMailResult(result) {
	if (result?.isError) return null
	const data = result?.structuredContent?.mail
	if (data?.mode === 'message' && mcpMailId(data.message?.id)) return data
	if (data?.mode === 'thread' && Array.isArray(data.messages)) return data
	if (data?.mode === 'inbox' && Array.isArray(data.messages) && Array.isArray(data.folders)
		&& [mcpMailListTool, mcpMailSearchTool].includes(data.navigation?.tool) && data.navigation.arguments) return data
	return null
}

/** @param {object} data admitted result @return {object} current card state and the inbox query shown on it */
function mcpMailCard(data) {
	const args = data.navigation?.arguments ?? {}
	const exactFolder = args.mailbox_id ?? (data.folders?.length === 1 ? data.folders[0].mailboxId : null)
	let filter = 'all'
	if (args.unread === true && args.has_attachments === true || args.unread === false) filter = null
	else if (args.unread === true) filter = 'unread'
	else if (args.has_attachments === true) filter = 'attachments'
	const subject = data.searchText ?? ''
	return { data, folder: exactFolder, filter, subject, locked: false }
}

/** @param {Function} t translator @param {string} action requested next step @param {number} messageId selected message
 * @param {string|undefined} partId selected attachment @return {string} visible request with identifiers only */
function mcpMailRequestText(t, action, messageId, partId) {
	if (action === 'save') {
		const parts = [partId, String(messageId)]
		return t('I want to save attachment #%1$s from email #%2$s to Files.').replace(/%([12])\$s/g, (_, index) => parts[Number(index) - 1])
	}
	const label = action === 'reply' ? 'I want to prepare a reply to email #%s.' : 'I want to prepare to forward email #%s.'
	return t(label).replace('%s', String(messageId))
}

/** Wire up the read-only server calls and the visible requests from the current message. */
function mountMcpMail() {
	const byId = (id) => document.getElementById(id)
	const content = byId('mail-content')
	const dictionary = JSON.parse(byId('mcp-translations').textContent)
	const branding = JSON.parse(byId('mcp-branding').textContent)
	let t = (text) => text
	let capabilities
	let current
	let backTo
	let history = []
	let revision = 0
	let busy = false
	let status = 'Loading…'
	let toolInfo
	let expectedMessage
	let lastHostMessage

	/** @return {boolean} whether the host allows the view's read-only calls */
	function canRead() {
		return Boolean(capabilities?.serverTools)
	}

	/** @param {object} card displayed card @return {boolean} whether chat actions may target its message */
	function canRequest(card) {
		const message = card?.data.message
		return Boolean(capabilities?.message?.text && !busy && message?.canRequest
			&& mcpMailId(message.id) && !mcpMailUnsafeTarget.test(message.subject))
	}

	/** @param {string} focusId requested focus target, preserved across redraws when enabled */
	function render(focusId = document.activeElement?.id) {
		content.hidden = !current
		content.setAttribute('aria-busy', String(busy))
		byId('mail-status').textContent = status ? t(status) : ''
		if (!current) {
			content.replaceChildren()
			return
		}
		const card = current
		const { data } = card
		const view = {
			t, locale: document.documentElement.lang, canRead: canRead(), busy,
			canRequest: canRequest(card), canBack: Boolean(backTo || canRead() && mcpMailId(data.message?.mailboxId)),
			locked: card.locked, folder: card.folder, subject: card.subject, filterName: card.filter, hasPrevious: history.length > 0,
			draft: (subject) => { if (current === card) card.subject = subject },
			filter: (event, folder, filter, query) => { if (current === card) filterInbox(event, card, folder, filter, query) },
			page: (event, direction) => { if (current === card) pageInbox(event, card, direction) },
			open: (event, id) => { if (current === card) openMessage(event, card, id) },
			back: (event) => { if (current === card) backToMessages(event, card) },
			send: (event, action, part) => sendRequest(event, card, action, part),
		}
		if (data.mode === 'message') {
			content.replaceChildren(mcpMailDetail(data.message, view))
		} else if (data.mode === 'thread') {
			const title = mcpMailNode('h2', '', t('Conversation'))
			title.id = 'mail-heading'
			title.tabIndex = -1
			content.replaceChildren(title, mcpMailList(data, view))
			if (data.truncated) content.append(mcpMailNode('p', 'mcp-muted', t('Only part of this conversation is shown.')))
		} else {
			content.replaceChildren(mcpMailToolbar(data, view), mcpMailList(data, view), mcpMailPager(data, view))
			if (data.skippedCount) content.append(mcpMailNode('p', 'mcp-muted', t('Some folders were skipped by Mail.')))
			content.append(mcpMailNode('p', 'mail-inbox-note mcp-muted',
				t(view.canRead
					? 'Open a message to read it here. Replying, archiving or marking a message goes through a plan and confirmation in chat.'
					: 'Ask in chat to open a message.')))
		}
		const target = focusId && byId(focusId)
		if (target && !target.disabled) target.focus()
		else if (focusId && focusId.startsWith('mail-')) (byId('mail-heading') ?? byId('mail-folder'))?.focus()
	}

	/** @param {string} message status message @param {boolean} clear whether the host changed the source card */
	function invalidate(message, clear = true) {
		revision++
		busy = false
		status = message
		if (clear) {
			current = backTo = null
			history = []
		}
		render()
	}

	const bridge = createMcpAppBridge({
		name: 'Nextcloud Mail', version: '1.0.0',
		tools: [mcpMailListTool, mcpMailSearchTool, mcpMailReadTool],
		onContext(context) {
			t = applyMcpAppContext(context, dictionary)
			applyMcpBranding(branding)
			const info = context.toolInfo
			if (toolInfo && (info?.id !== toolInfo.id || info?.tool?.name !== toolInfo.tool?.name)) {
				expectedMessage = undefined
				invalidate('Loading…')
			} else render()
			toolInfo = info
		},
		onInput(args) {
			expectedMessage = args?.message_id
			invalidate('Loading…')
		},
		onResult(result) {
			const data = mcpMailResult(result)
			if (data?.mode === 'message' && expectedMessage != null && data.message.id !== expectedMessage) return
			const hostMessage = data?.mode === 'message' ? JSON.stringify([toolInfo?.id, data.message.id]) : null
			if (hostMessage && hostMessage === lastHostMessage && current?.data.mode === 'message'
				&& current.data.message.id === data.message.id && !backTo) return
			invalidate(data ? '' : 'Mail is unavailable in this card.')
			if (!data) return
			current = mcpMailCard(data)
			current.locked = Boolean(hostMessage && hostMessage === lastHostMessage)
			lastHostMessage = hostMessage
			render()
		},
		onCancel() {
			if (current) current.locked = true
			invalidate('Cancelled', !current)
		},
		onTeardown() { invalidate('Mail is unavailable in this card.') },
	})

	/** @param {Event} event genuine activation @param {object} navigation tool and arguments
	 * @param {Function} accept updates navigation after a successful read @param {string} focusId target after success */
	async function read(event, { tool, arguments: args }, accept, focusId) {
		if (event?.isTrusted !== true || !canRead() || busy) return
		const request = ++revision
		const previousFocus = document.activeElement?.id
		busy = true
		status = 'Loading…'
		render()
		try {
			const data = mcpMailResult(await bridge.callTool(tool, args))
			if (request !== revision) return
			if (!data || (tool === mcpMailReadTool ? data.mode !== 'message' || data.message.id !== args.message_id : data.mode !== 'inbox')) {
				throw new Error('Unexpected Mail result')
			}
			accept()
			current = mcpMailCard(data)
			status = ''
		} catch {
			if (request === revision) status = 'Could not complete this action.'
		} finally {
			if (request === revision) {
				busy = false
				render(status ? previousFocus : focusId)
			}
		}
	}

	/** @param {Event} event genuine activation @param {object} card current inbox @param {number} folder admitted folder
	 * @param {string} filter chosen filter @param {string} query user-entered subject fragment */
	function filterInbox(event, card, folder, filter, query) {
		if (!mcpMailId(folder) || !card.data.folders.some(({ mailboxId }) => mailboxId === folder)) return
		const args = { mailbox_id: folder }
		const subject = query.trim()
		if (subject) args.subject = subject
		if (filter === 'unread') args.unread = true
		if (filter === 'attachments') args.has_attachments = true
		const tool = Object.keys(args).length === 1 ? mcpMailListTool : mcpMailSearchTool
		read(event, { tool, arguments: args }, () => { history = [] }, document.activeElement?.id || 'mail-heading')
	}

	/** @param {Event} event genuine activation @param {object} card inbox page @param {'previous'|'next'} direction */
	function pageInbox(event, { data }, direction) {
		if (direction === 'previous' && history.length > 0) {
			read(event, history.at(-1), () => { history.pop() }, 'mail-previous')
		} else if (direction === 'next' && typeof data.nextCursor === 'string' && data.nextCursor !== '') {
			const next = { tool: data.navigation.tool, arguments: { ...data.navigation.arguments, cursor: data.nextCursor } }
			read(event, next, () => { history.push(data.navigation) }, 'mail-next')
		}
	}

	/** @param {Event} event genuine activation @param {object} card current list @param {number} id selected message */
	function openMessage(event, card, id) {
		if (!mcpMailId(id)) return
		read(event, { tool: mcpMailReadTool, arguments: { message_id: id } }, () => {
			backTo = { card, focus: 'mail-row-' + id }
		}, 'mail-heading')
	}

	/** @param {Event} event genuine activation @param {object} card current message */
	function backToMessages(event, card) {
		if (event?.isTrusted !== true || busy) return
		if (backTo) {
			const { card: list, focus } = backTo
			backTo = null
			current = list
			revision++
			status = ''
			render(focus)
		} else if (mcpMailId(card.data.message.mailboxId)) {
			read(event, { tool: mcpMailListTool, arguments: { mailbox_id: card.data.message.mailboxId } },
				() => { history = [] }, 'mail-heading')
		}
	}

	/** @param {Event} event genuine activation @param {object} card source message card
	 * @param {'reply'|'forward'|'save'} action selected action @param {object|undefined} part selected attachment */
	async function sendRequest(event, card, action, part) {
		if (event?.isTrusted !== true || card !== current || card.locked || !canRequest(card)) return
		const message = card.data.message
		if (action === 'save' && (!part?.canRequest || !mcpMailPartId(part.id) || mcpMailUnsafeTarget.test(part.name))) return
		const request = revision
		const focusId = document.activeElement?.id
		const text = mcpMailRequestText(t, action, message.id, part?.id)
		const refused = 'The host refused the message. Try again or reply in the chat.'
		const uncertain = 'Delivery could not be verified. Check the chat before trying again.'
		card.locked = true
		status = 'Loading…'
		render()
		let feedback
		try {
			const result = await bridge.sendMessage([{ type: 'text', text }])
			feedback = result?.isError === true ? refused
				: result && typeof result === 'object' && !Array.isArray(result) ? 'Request sent to chat.' : uncertain
		} catch (error) {
			feedback = error instanceof McpAppHostRejection ? refused : uncertain
		}
		if (revision === request && current === card) {
			card.locked = feedback !== refused
			status = feedback
			render(focusId)
		}
	}

	bridge.connect().then((host) => {
		capabilities = host
		render()
	}).catch(() => invalidate('Mail is unavailable in this card.'))
}

mountMcpMail()
