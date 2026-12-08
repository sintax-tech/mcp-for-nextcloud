/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/**
 * The user's own resource scope, read only (issue #4, B7; contracts B.6): for Files, Calendar, Tasks, Deck and Mail, whether the
 * MCP tools reach every resource or only the ones the administrator selected. GET /api/my/scope answers for the
 * signed-in user only. A scope that cannot be read is said so, never shown as unrestricted.
 */
(function () {
	'use strict'
	const status = document.getElementById('mcp-my-scope-status')
	const list = document.getElementById('mcp-my-scope-list')
	if (!status || !list) return

	function el(tag, props = {}, children = []) {
		const node = document.createElement(tag)
		Object.assign(node, props)
		node.append(...children)
		return node
	}
	function line(module, scope) {
		const names = scope.items.map((item) => item.found === false ? t('mcp', 'a resource that no longer exists') : (item.path || item.name))
		if (scope.mode !== 'restricted') {
			return { files: t('mcp', 'Files: every folder'), calendar: t('mcp', 'Calendar: every calendar'), tasks: t('mcp', 'Tasks: every task list'), deck: t('mcp', 'Deck: every board'), mail: t('mcp', 'Mail: every account'), tables: t('mcp', 'Tables: every table'), notes: t('mcp', 'Notes: every folder'), talk: t('mcp', 'Talk: every conversation') }[module]
		}
		if (names.length === 0) {
			return { files: t('mcp', 'Files: no folder'), calendar: t('mcp', 'Calendar: no calendar'), tasks: t('mcp', 'Tasks: no task list'), deck: t('mcp', 'Deck: no board'), mail: t('mcp', 'Mail: no account'), tables: t('mcp', 'Tables: no table'), notes: t('mcp', 'Notes: no folder'), talk: t('mcp', 'Talk: no conversation') }[module]
		}
		return { files: t('mcp', 'Files: only {names}', { names: names.join(', ') }, undefined, { escape: false }), calendar: t('mcp', 'Calendar: only {names}', { names: names.join(', ') }, undefined, { escape: false }), tasks: t('mcp', 'Tasks: only {names}', { names: names.join(', ') }, undefined, { escape: false }), deck: t('mcp', 'Deck: only {names}', { names: names.join(', ') }, undefined, { escape: false }), mail: t('mcp', 'Mail: only {names}', { names: names.join(', ') }, undefined, { escape: false }), tables: t('mcp', 'Tables: only {names}', { names: names.join(', ') }, undefined, { escape: false }), notes: t('mcp', 'Notes: only {names}', { names: names.join(', ') }, undefined, { escape: false }), talk: t('mcp', 'Talk: only {names}', { names: names.join(', ') }, undefined, { escape: false }) }[module]
	}

	async function load() {
		status.textContent = t('mcp', 'Loading…')
		try {
			const response = await fetch(OC.generateUrl('/apps/mcp/api/my/scope'), { headers: { Accept: 'application/json', requesttoken: OC.requestToken } })
			const data = await response.json().catch(() => ({}))
			if (!response.ok) throw new Error(String(response.status))
			list.replaceChildren(...['files', 'calendar', 'tasks', 'deck', 'mail', 'tables', 'notes', 'talk'].map((module) => el('li', { textContent: line(module, data.modules[module]) })))
			status.textContent = ''
		} catch (error) {
			list.replaceChildren()
			status.textContent = t('mcp', 'Your resource scope cannot be read right now. Try again later.')
		}
	}
	load()
})()
