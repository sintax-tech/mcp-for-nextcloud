/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const mcpDeckPageSize = 10

/** Format one Deck message with native values, using a single token replacement pass. */
function deckText(translate, key, values) {
	return translate(key).replace(/\{(\w+)\}/g, (token, name) => values[name] ?? token)
}

/** Native assignee names remain available to keyboard and screen-reader users at the card level. */
function deckMetadata(card, translate, detail = false) {
	const meta = mcpReadNode('span', '', 'deck-meta')
	if (card.done != null) meta.append(mcpReadNode('span', translate('Completed')))
	if (/^\d{4}-\d{2}-\d{2}$/.test(card.duedate ?? '')) {
		const date = new Date(card.duedate + 'T00:00:00Z').toLocaleDateString(document.documentElement.lang, {
			day: 'numeric', month: 'short', timeZone: 'UTC',
		})
		meta.append(mcpReadNode('span', deckText(translate, card.overdue ? 'Overdue since {date}' : 'Due {date}', { date }),
			card.overdue ? 'deck-late' : ''))
	}
	if (Number.isSafeInteger(card.commentsCount) && card.commentsCount > 0) {
		meta.append(mcpReadNode('span', deckText(translate, 'Comments: {count}', {
			count: card.commentsCount.toLocaleString(document.documentElement.lang),
		})))
	}
	const users = mcpReadNode('span', '', 'deck-initials')
	for (const { displayName } of card.assignedUsers ?? []) {
		if (!displayName) continue
		const initials = displayName.trim().split(/\s+/u).slice(0, 2).map((part) => Array.from(part)[0] ?? '').join('')
		const node = mcpReadNode('span', detail ? displayName : initials.toLocaleUpperCase(document.documentElement.lang), detail ? '' : 'deck-initial')
		node.title = displayName
		if (!detail) node.setAttribute('aria-hidden', 'true')
		users.append(node)
		if (!detail) {
			const accessible = mcpReadNode('span', displayName, 'mcp-read-sr')
			users.append(accessible)
		}
	}
	meta.append(users)
	return meta
}

/** The same card detail link is activated by click, Enter or Space. */
function deckCardButton(card, translate, interactive, choose) {
	const button = mcpReadNode(interactive ? 'button' : 'div', '', 'deck-card')
	const title = mcpReadNode(card.done == null ? 'strong' : 'del', card.title)
	button.append(title)
	if (interactive) {
		button.type = 'button'
		button.id = 'deck-card-' + card.id
		button.addEventListener('click', () => choose(card))
	}
	const labels = mcpReadNode('span', '', 'deck-labels')
	for (const label of card.labels ?? []) {
		const chip = mcpReadNode('span', label.displayTitle ?? label.title, 'deck-label')
		const color = mcpReadColor(label.color)
		if (color) {
			chip.style.backgroundColor = color
			chip.style.color = relativeLuminance(color) > 0.179 ? '#000000' : '#ffffff'
		}
		labels.append(chip)
	}
	if (labels.childElementCount > 0) button.append(labels)
	button.append(deckMetadata(card, translate))
	const item = document.createElement('li')
	item.append(button)
	return item
}

/** Render the current page of a column. An unloaded column remains reachable by keyboard. */
function deckColumn(stack, page, translate, canRead, changePage, choose) {
	const column = mcpReadNode('section', '', 'deck-column')
	const title = mcpReadNode('h3', stack.title || translate('List'))
	title.id = 'deck-stack-' + stack.id
	column.setAttribute('aria-labelledby', title.id)
	if (Number.isSafeInteger(stack.cardsCount)) {
		const count = mcpReadNode('span', stack.cardsCount.toLocaleString(document.documentElement.lang), 'mcp-muted')
		count.setAttribute('aria-label', deckText(translate, 'Cards: {count}', { count: count.textContent }))
		title.append(count)
	}
	column.append(title)
	const button = (action, name, offset) => {
		const node = mcpReadNode('button', translate(name))
		node.type = 'button'
		node.id = 'deck-' + action + '-' + stack.id
		node.addEventListener('click', () => changePage(stack.id, offset, node.id))
		return node
	}
	if (!page) {
		if (canRead) column.append(button('load', 'Load cards', 0))
		return column
	}
	if (page.cards.length) {
		const list = mcpReadNode('ul', '', 'deck-cards')
		for (const card of page.cards) list.append(deckCardButton(card, translate, canRead, choose))
		column.append(list)
	} else {
		column.append(mcpReadNode('p', translate('No cards'), 'mcp-muted'))
	}
	if (canRead && (page.offset > 0 || !page.ended)) {
		const pager = mcpReadNode('div', '', 'deck-pager')
		const previous = button('previous', 'Previous page', Math.max(0, page.offset - mcpDeckPageSize))
		previous.disabled = page.offset === 0
		pager.append(previous)
		const next = button('next', 'Next page', page.offset + page.cards.length)
		next.disabled = page.ended
		pager.append(next)
		column.append(pager)
	}
	return column
}
