/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const assert = require('node:assert/strict')
const vm = require('node:vm')

/** Exercise the packaged standalone HTML with a deterministic DOM and a simulated MCP host. */
function mountReadView(html, branding = { name: 'Example Cloud', accent: '#fff000' }) {
	const state = { active: null }
	const handlers = new Map()
	const messages = []
	const timers = new Map()
	const host = { postMessage(message) { messages.push(structuredClone(message)) } }
	const window = {
		parent: host,
		addEventListener: (name, callback) => handlers.set(name, callback),
		removeEventListener: (name) => handlers.delete(name),
		matchMedia: () => ({ matches: false }),
		setTimeout(callback) { const id = Symbol(); timers.set(id, callback); return id },
		clearTimeout: (id) => timers.delete(id),
	}

	function node(tag) {
		const events = new Map()
		const attrs = new Map()
		const styles = new Map()
		let text = ''
		return {
			tag, id: '', hidden: false, disabled: false, dataset: {}, children: [], parentElement: null,
			style: { setProperty: (key, value) => styles.set(key, value), removeProperty: (key) => styles.delete(key) },
			get textContent() { return text + this.children.map((child) => child.textContent).join('') },
			set textContent(value) { text = value == null ? '' : String(value); this.children = [] },
			get childElementCount() { return this.children.length },
			append(...children) {
				for (const child of children) child.parentElement = this
				this.children.push(...children)
			},
			replaceChildren(...children) { this.textContent = ''; this.append(...children) },
			focus() { state.active = this },
			closest() { return this.hidden ? this : this.parentElement?.closest() },
			setAttribute: (name, value) => attrs.set(name, value),
			getAttribute: (name) => attrs.get(name),
			addEventListener: (name, callback) => events.set(name, callback),
			emit: (name, event = { isTrusted: true, preventDefault() {} }) => events.get(name)?.(event),
			querySelector() { return this.children.find((child) => child.tag === 'button' && !child.disabled) },
		}
	}

	const root = node('html')
	root.lang = 'en'
	const body = node('body')
	const parents = [body]
	const translated = []
	const markup = html.split('<body>')[1].split('<template')[0]
	for (const [full, closing, tag, attrs] of markup.matchAll(/<(\/?)(\w+)\b([^>]*)>/g)) {
		if (closing) {
			if (parents.at(-1).tag === tag) parents.pop()
			continue
		}
		const child = node(tag)
		child.id = attrs.match(/\bid="([^"]+)"/)?.[1] ?? ''
		child.hidden = /\bhidden\b/.test(attrs)
		child.className = attrs.match(/\bclass="([^"]+)"/)?.[1] ?? ''
		const key = attrs.match(/data-i18n="([^"]+)"/)?.[1]
		if (key) {
			child.dataset.i18n = key
			child.dataset.i18nAttribute = attrs.match(/data-i18n-attribute="([^"]+)"/)?.[1]
			translated.push(child)
		}
		parents.at(-1).append(child)
		if (!['img', 'path'].includes(tag) && !full.endsWith('/>')) parents.push(child)
	}
	for (const [id, value] of [
		['mcp-translations', html.match(/id="mcp-translations">([^<]*)<\/script>/)[1]],
		['mcp-branding', JSON.stringify(branding)],
	]) {
		const child = node('script')
		child.id = id
		child.textContent = value
		body.append(child)
	}

	function descendants(parent) {
		return parent.children.flatMap((child) => [child, ...descendants(child)])
	}
	const get = (id) => descendants(body).find((item) => item.id === id)
	const context = {
		window,
		document: {
			body, documentElement: root, createElement: node, createElementNS: (_, tag) => node(tag), getElementById: get,
			get activeElement() { return state.active },
			querySelectorAll: () => translated,
		},
		getComputedStyle: () => ({ getPropertyValue: () => root.dataset.theme === 'dark' ? '#171717' : '#ffffff' }),
	}
	vm.runInNewContext(html.match(/<script>([\s\S]*?)<\/script>/)[1], context)
	return {
		root, get, messages, descendants,
		get active() { return state.active },
		get last() { return messages.at(-1) },
		deliver(payload) { handlers.get('message')?.({ source: host, data: { jsonrpc: '2.0', ...payload } }) },
		press(id) {
			const button = get(id)
			assert.equal(button.tag, 'button')
			assert(!button.closest() && !button.disabled)
			button.focus()
			button.emit('click', { isTrusted: true })
		},
	}
}

const turn = () => new Promise(setImmediate)
async function startReadView(html, result, capabilities, locale = 'en', theme = 'light') {
	const view = mountReadView(html)
	view.deliver({ id: view.last.id, result: {
		protocolVersion: '2026-01-26', hostCapabilities: capabilities, hostContext: { locale, theme },
	} })
	await turn()
	view.deliver({ method: 'ui/notifications/tool-result', params: result })
	await turn()
	return view
}

async function replyToRead(view, expected, result) {
	const call = view.last
	assert.equal(call.method, 'tools/call')
	assert.deepEqual(call.params, expected)
	view.deliver({ id: call.id, result })
	await turn()
}

module.exports = { startReadView, replyToRead, turn }
