/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const assert = require('node:assert/strict')
const test = require('node:test')
const { extractMember } = require('./extract-bundle.cjs')
const { startReadView, replyToRead, turn } = require('./read-view-sandbox.cjs')
const fixture = require('./fixtures/read-views.cjs')
const archive = process.env.MCP_PACKAGE
const skip = archive === undefined ? 'MCP_PACKAGE is needed to exercise the installed HTML' : false
const html = () => extractMember(archive, 'mcp/js/mcp-chat-deck.html')

test('large boards contain independent column pages and an empty next page marks the end', { skip }, async () => {
	const stacks = Array.from({ length: 40 }, (_, index) => ({
		id: index + 71, boardId: 7, title: 'List ' + (index + 1), cardsCount: index === 0 ? 30 : 500,
	}))
	const view = await startReadView(html(), fixture.stackResult(7, stacks), { serverTools: {} })
	await replyToRead(view, { name: 'deck_list_boards', arguments: {} }, fixture.boardsResult)
	const page = (id, offset, count = 10) => fixture.cardPage(id, offset,
		Array.from({ length: count }, (_, index) => fixture.card(id * 100 + offset + index, id, undefined, {
			labels: [{ title: 'Urgent\u202E', displayTitle: 'Urgent\uFFFD', color: 'b53e36' }],
		})))
	const reply = (id, offset, count) => replyToRead(view,
		{ name: 'deck_list_cards', arguments: { stackId: id, offset, limit: 10 } }, page(id, offset, count))
	for (const id of [71, 72, 73]) await reply(id, 0)
	assert.equal(view.get('deck-columns').children.length, 40)
	assert.equal(view.messages.filter(({ method }) => method === 'tools/call').length, 4)
	const cards = (id) => view.get('deck-stack-' + id).parentElement.children[1].children
	assert.equal(cards(71).length, 10)
	assert.equal(view.get('deck-card-7100').children[1].children[0].textContent, 'Urgent\uFFFD')
	assert.equal(cards(72).length, 10)
	assert(view.get('deck-load-110'))

	for (const offset of [10, 20]) {
		view.press('deck-next-71')
		await reply(71, offset)
		assert(view.get('deck-card-' + (7100 + offset)))
		assert(view.get('deck-card-7200'))
	}
	view.press('deck-next-71')
	await reply(71, 30, 0)
	assert(view.get('deck-card-7120'))
	assert(view.get('deck-next-71').disabled)
	assert.equal(view.active.id, 'deck-previous-71')

	const picker = view.get('deck-selector')
	picker.value = '8'
	picker.emit('change')
	await replyToRead(view, { name: 'deck_list_stacks', arguments: { boardId: 8 } }, fixture.stackResult(8, []))
	assert.equal(view.get('deck-board-name').textContent, 'Operations')
	assert(!view.get('deck-card-7120'))
})

test('readable card detail uses keyboard focus and preserves the choice on a refused visible message', { skip }, async () => {
	const card = fixture.examples[3]
	const view = await startReadView(html(), fixture.cardPage(card.stackId, 0, [card]), { serverTools: {}, message: { text: {} } }, 'pt-BR', 'dark')
	await replyToRead(view, { name: 'deck_list_boards', arguments: {} }, fixture.boardsResult)
	await replyToRead(view, { name: 'deck_list_stacks', arguments: { boardId: 7 } }, fixture.stackResult(7, [fixture.stacks[1]]))
	view.press('deck-card-721')
	await replyToRead(view, { name: 'deck_read_card', arguments: { cardId: 721 } }, fixture.detail(card))
	assert.equal(view.active.id, 'deck-title')
	assert.equal(view.get('deck-send').children[1].textContent, 'Usar este cartão no chat')
	assert.match(view.get('deck-detail-meta').textContent, /Comentários: 2/)
	assert.equal(view.root.dataset.theme, 'dark')
	view.press('deck-send')
	assert.equal(view.last.method, 'ui/message')
	assert.match(view.last.params.content[0].text, /Escolhi o cartão .*721.*Studio projects/)
	view.deliver({ id: view.last.id, result: { isError: true } })
	await turn()
	assert.equal(view.last.method, 'ui/update-model-context')
	assert.equal(view.last.params.structuredContent.selected_card.cardId, 721)
	view.deliver({ id: view.last.id, result: {} })
	await turn()
	view.press('deck-back')
	assert.equal(view.active.id, 'deck-card-721')
})

test('Deck uses all four catalogs and omits server calls without serverTools', { skip }, async () => {
	const expected = ['Use this card in chat', 'Usar este cartão no chat', 'Usar esta tarjeta en el chat', 'Diese Karte im Chat verwenden']
	for (const [index, locale] of ['en', 'pt-BR', 'es', 'de'].entries()) {
		const view = await startReadView(html(), fixture.detail(fixture.examples[0]), { message: { image: {} } }, locale)
		assert.equal(view.get('deck-send').children[1].textContent, expected[index])
		assert(view.get('deck-back').hidden)
		assert.equal(view.messages.filter(({ method }) => method === 'tools/call').length, 0)
		view.press('deck-send')
		assert.equal(view.last.method, 'ui/update-model-context')
	}
})
