/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const assert = require('node:assert/strict')
const vm = require('node:vm')

/** DOM and sandbox proxy for the installed Files HTML, with deterministic timers and focus. */
function mountFiles(html, branding = {}) {
	const events = new Map()
	const timers = new Map()
	const messages = []
	const nodes = new Map()
	let timerId = 0
	let focused
	const host = { postMessage(message, origin) {
		assert.equal(origin, '*')
		messages.push(structuredClone(message))
	} }
	const window = {
		parent: host,
		addEventListener: (name, handler) => events.set(name, handler),
		removeEventListener: (name) => events.delete(name),
		matchMedia: () => ({ matches: false }),
		setTimeout(fn) { timers.set(++timerId, fn); return timerId },
		clearTimeout: (id) => timers.delete(id),
	}
	const root = { lang: 'en', dataset: {}, style: new Map() }
	root.style.setProperty = root.style.set.bind(root.style)
	root.style.removeProperty = root.style.delete.bind(root.style)

	function node(tag) {
		const handlers = new Map()
		const attributes = new Map()
		return {
			tag, hidden: false, disabled: false, isConnected: true, dataset: {}, textContent: '', children: [],
			addEventListener: (name, handler) => handlers.set(name, handler),
			focus() { focused = this },
			press(key) {
				assert.equal(focused, this)
				assert.equal(this.hidden || this.disabled, false)
				assert.equal(key, 'Enter')
				if (tag === 'button') handlers.get('click')()
				else if (tag === 'input') nodes.get('mcp-files-search').submit()
				else assert.fail('Element does not support keyboard activation')
			},
			submit: () => handlers.get('submit')({ preventDefault() {} }),
			setAttribute: (name, value) => attributes.set(name, value),
			removeAttribute: (name) => attributes.delete(name),
			getAttribute: (name) => attributes.get(name),
			append(...children) { this.children.push(...children) },
			querySelector(selector) { return this.children.find((child) => child.tag === selector) },
			replaceChildren(...children) {
				for (const child of this.children) if (child.querySelector('button')) child.querySelector('button').isConnected = false
				this.children = children
			},
			querySelectorAll(selector) { return this.children.map((item) => item.querySelector(selector)).filter(Boolean) },
		}
	}
	function row() {
		const template = new Map([
			['button', node('button')], ['svg path', node('path')], ['strong', node('strong')],
			['.path', node('small')], ['.details', node('small')],
		])
		return { querySelector: (selector) => template.get(selector) }
	}
	const i18n = []
	for (const [, tag, id, rest] of html.matchAll(/<(\w+)\b[^>]*\bid="([^"]+)"([^>]*)>/g)) {
		const element = node(tag)
		const key = rest.match(/data-i18n="([^"]+)"/)?.[1]
		if (key) {
			element.textContent = element.dataset.i18n = key
			element.dataset.i18nAttribute = rest.match(/data-i18n-attribute="([^"]+)"/)?.[1]
			i18n.push(element)
		}
		element.hidden = /\bhidden\b/.test(rest)
		nodes.set(id, element)
	}
	nodes.get('mcp-files-row').content = { firstElementChild: { cloneNode: row } }
	nodes.get('mcp-translations').textContent = html.match(/id="mcp-translations">([^<]*)<\/script>/)[1]
	nodes.get('mcp-branding').textContent = JSON.stringify(branding)
	const document = { documentElement: root, querySelectorAll: () => i18n, getElementById: (id) => nodes.get(id), createElement: node }
	const getComputedStyle = () => ({ getPropertyValue: () => root.dataset.theme === 'dark' ? '#171717' : '#ffffff' })
	const script = html.match(/<script>([\s\S]*?)<\/script>/)[1]
	vm.runInNewContext(script, { document, window, getComputedStyle })
	return {
		root, messages, timers,
		get focus() { return focused },
		get title() { return document.title },
		get last() { return messages.at(-1) },
		get rows() { return nodes.get('mcp-files-entries').children },
		get: (name) => nodes.get('mcp-files-' + name),
		deliver(payload, source = host) { events.get('message')?.({ source, data: { jsonrpc: '2.0', ...payload } }) },
		press(element) { element.focus(); element.press('Enter') },
	}
}

module.exports = { mountFiles }
