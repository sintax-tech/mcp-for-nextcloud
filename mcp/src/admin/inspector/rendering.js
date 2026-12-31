/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Register the inspector rendering unit on the shared app namespace.
 * @param {object} admin app registry
 * @return {void} registers the focused operations
 */
(function (admin) {
	'use strict'

	admin.modules.inspector = admin.modules.inspector || {}
	/** Attach effective access tables, module summaries and individual grant explanations.
	 * @param {object} context inspector controls, live request sequences and attached presentation operations
	 * @return {void}
	 */
	admin.modules.inspector.rendering = function (context) {
		/**
		 * One line per module for access now, with a separate list of operations that would become available.
		 * @param {object[]} operations effective access rows returned by the inspector
		 * @return {HTMLElement}
		 */
		function renderModules(operations) {
			const general = context.generalBlock(operations) !== null
			const levels = window.OCA.Mcp.Admin.levels
			const byModule = new Map()
			for (const row of operations) {
				if (!byModule.has(row.module)) byModule.set(row.module, [])
				byModule.get(row.module).push(row)
			}
			const levelName = window.OCA.Mcp.Admin.levelLabels()
			const items = [...byModule.entries()].map(([module, rows]) => {
				const operationList = rows.map((row) => row.operation)
				const capability = context.shown?.capabilityReasons?.[module]
				// One hidden group, or a list of them when each has its own reason.
				const groups = [].concat(capability?.also ?? [])
				const blockedBy = (reason) => rows.filter((row) => row.blockingGate === reason.code && reason.operations?.includes(row.operation))
				const affected = capability ? blockedBy(capability) : []
				const limited = [...affected, ...groups.flatMap(blockedBy)]
				const partial = limited.length > 0 && limited.length < rows.length
				const values = Object.fromEntries(rows.map((row) => [row.operation,
					partial && limited.includes(row) ? row.grant.allowed : row.allowed]))
				const level = levels ? levels.levelOf(module, operationList, values) : null
				const gate = rows[0].blockingGate
				const blocked = gate !== null && gate !== 'grant' && rows.every((row) => row.allowed === false && row.blockingGate === gate) ? gate : null
				const origin = levels ? levels.originOf(operationList, Object.fromEntries(rows.map((row) => [row.operation, row.grant]))) : null
				const denied = rows.some((row) => row.grant?.source === 'module_deny')
				const source = denied ? t('mcp', 'Denied for the whole module') : origin === null ? '' : origin.source === 'individual' ? context.individualText(rows) : {
					invalid: t('mcp', 'Invalid stored value (denied)'),
					group: t('mcp', 'Group: {groups}', { groups: origin.groupIds.join(', ') }),
					unknown: t('mcp', 'Group awaiting confirmation: {groups}', { groups: origin.groupIds.join(', ') }),
					default: t('mcp', 'Default'),
				}[origin.source]
				const scope = rows[0].scope && rows[0].scope.mode === 'restricted' ? t('mcp', 'Restricted to {count}', { count: rows[0].scope.count }) : ''
				const state = blocked !== null
					? context.el('span', { className: 'mcp-inspector-blocked', textContent: t('mcp', 'Blocked') })
					: context.el('span', { className: level === 'unknown' ? 'mcp-inspector-unknown' : 'mcp-inspector-level', textContent: level === null ? '' : levelName[level] || level })
				const pending = rows.filter((row) => row.activationRequired?.length)
				const activation = pending.length === 0 ? '' : t('mcp', '{activation}: {operations}', {
					activation: context.activationText(pending[0].activationRequired),
					operations: pending.map((row) => context.operationName(row.operation)).join(', '),
				}, undefined, { escape: false })
				const unavailable = partial && affected.length ? t('mcp', 'Unavailable operations: {operations}. {reason}', {
					operations: affected.map((row) => context.operationName(row.operation)).join(', '),
					reason: context.gateText(capability.code, module),
				}, undefined, { escape: false }) : ''
				const tools = capability?.tools?.length && !general
					? t('mcp', 'Unavailable tools: {tools}. {reason}', {
						tools: capability.tools.join(', '), reason: context.gateText(capability.toolReason || capability.code, module),
					}, undefined, { escape: false }) : ''
				const also = general ? [] : groups.filter((hidden) => hidden.tools?.length)
					.map((hidden) => t('mcp', 'Unavailable tools: {tools}. {reason}', {
						tools: hidden.tools.join(', '), reason: context.gateText(hidden.code, module),
					}, undefined, { escape: false }))
				const detail = [blocked !== null && !general ? context.gateText(blocked, module) : '', source, scope, activation, tools || unavailable, capability?.toolReason && tools ? unavailable : '', ...also].filter(Boolean).join(' — ')
				return context.el('li', { className: 'mcp-inspector-module' }, [context.el('span', { className: 'mcp-inspector-module-name', textContent: context.moduleName(module) }), state, context.el('span', { className: 'mcp-hint', textContent: detail })])
			})
			const list = context.el('ul', { className: 'mcp-inspector-modules' }, items)
			return context.el('div', {}, [context.el('h4', { textContent: t('mcp', 'Effective now') }), list])
		}

		/**
		 * Where a module's individual values come from, as the matrix says it: an exception when one of them differs from what
		 * the person inherits, what they repeat when every one only repeats it, and "set for this person" until that is known.
		 * @param {object[]} rows effective access rows for one module
		 * @return {string}
		 */
		function individualText(rows) {
			const individual = rows.filter((row) => row.grant?.source === 'individual_allow' || row.grant?.source === 'individual_deny')
			const known = individual.map((row) => context.kinds?.get(row.module + '/' + row.operation))
			if (context.kinds === null || known.some((kind) => !kind)) return t('mcp', 'Set for this person')
			if (known.some((kind) => kind.kind === 'exception')) return t('mcp', 'Exception: differs from what the person inherits')
			const repeated = Object.fromEntries(rows.map((row) => {
				const index = individual.indexOf(row)
				return [row.operation, index < 0 ? row.grant : known[index].after || { source: 'default', groupIds: [] }]
			}))
			const origin = window.OCA.Mcp.Admin.levels.originOf(rows.map((row) => row.operation), repeated)
			const text = {
				group: t('mcp', 'Group: {groups}', { groups: origin.groupIds.join(', ') }),
				unknown: t('mcp', 'Group awaiting confirmation: {groups}', { groups: origin.groupIds.join(', ') }),
			}[origin.source] || t('mcp', 'Default')
			return text + ' — ' + t('mcp', 'also set for this person, with the same value')
		}

		/** Store and draw the inspected access result, catalog, verdict and operation details.
		 * @param {object} data settings or access response returned by the API
		 * @return {void}
		 */
		function renderAccess(data) {
			context.shown = data
			context.catalog = {}
			const rows = data.operations.map((row) => {
				;(context.catalog[row.module] = context.catalog[row.module] || []).push(row.operation)
				const scope = row.scope && row.scope.mode === 'restricted' ? ' · ' + t('mcp', 'Restricted to {count}', { count: row.scope.count }) : ''
				return context.el('tr', {}, [
					context.el('th', { scope: 'row', textContent: context.moduleName(row.module) + ': ' + context.operationName(row.operation) }),
					context.el('td', { textContent: context.resultText(row.allowed), className: 'mcp-inspector-' + (row.allowed === true ? 'allowed' : row.allowed === false ? 'blocked' : 'unknown') }),
					context.el('td', { textContent: row.blockingGate === null ? '—' : context.gateText(row.blockingGate, row.module) }),
					context.el('td', { textContent: context.grantText(row) + scope }),
					context.el('td', { textContent: row.activationRequired?.length ? context.activationText(row.activationRequired) : '—' }),
				])
			})
			const head = context.el('tr', {}, [t('mcp', 'Operation'), t('mcp', 'Effective now'), t('mcp', 'First check that blocks'), t('mcp', 'Grant'), t('mcp', 'Allowed after activation')].map((text) => context.el('th', { scope: 'col', textContent: text })))
			const table = context.el('table', { className: 'mcp-inspector-table' }, [context.el('caption', { textContent: t('mcp', 'Effective access of {user}', { user: context.inspected }) }), context.el('thead', {}, [head]), context.el('tbody', {}, rows)])
			context.access.replaceChildren(...context.renderVerdict(data.operations), context.renderModules(data.operations),
				context.el('details', { className: 'mcp-inspector-all' }, [context.el('summary', { textContent: t('mcp', 'Every operation') }), table]))
		}

		Object.assign(context, { renderModules, individualText, renderAccess })
	}
})((globalThis.window || globalThis).OCA.Mcp.Admin)
