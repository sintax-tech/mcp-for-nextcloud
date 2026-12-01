/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Attach saved group scope rows without changing the grants fieldset or matrix layout.
 * @param {object} admin shared administrator registry
 * @return {void}
 */
(function (admin) {
	'use strict'
	admin.modules.groupScope = admin.modules.groupScope || {}
	/** Own the current group's complete summary and its explicit member navigation control.
	 * @param {object} context existing groups editor
	 * @return {void}
	 */
	admin.modules.groupScope.entry = function (context) {
		let groupId = null, member = '', rows = null, failed = false, unsupported = false, sequence = 0, memberInput = null
		/** Read a complete saved summary; superseded or failed reads never become neutral rows.
		 * @return {Promise<void>}
		 */
		async function load() {
			const gid = groupId, mine = ++sequence
			rows = null
			failed = false
			unsupported = false
			try {
				const data = await context.api('GET', '/api/group-scope?' + new URLSearchParams({ groupId: gid }))
				if (mine !== sequence || context.current?.groupId !== gid) return
				if (data.subjectType !== 'group' || data.groupId !== gid || typeof data.revision !== 'string') throw new TypeError('Invalid group scope summary')
				rows = data.rows
				context.render()
			} catch (error) {
				if (mine !== sequence || context.current?.groupId !== gid) return
				rows = null
				unsupported = error.data?.error === 'UnsupportedGroupSource'
				failed = !unsupported
				context.render()
			}
		}

		/** Open a group scope only after the administrator supplies a separate member context.
		 * @param {string} gid exact native group ID
		 * @param {string} module selected family
		 * @return {void}
		 */
		function open(gid, module) {
			if (gid !== groupId || context.current?.groupId !== gid) return
			if (member === '') {
				context.say(t('mcp', 'Choose a member of this group to browse their collections.'), true)
				memberInput?.focus?.()
				return
			}
			admin.scope?.openGroup(gid, member, module, document.activeElement)
		}

		/** Build the additional rows outside grants; trust for granting is deliberately not consulted.
		 * @param {string} gid exact group currently being rendered
		 * @return {HTMLElement[]} member control followed by saved rows or an honest loading/error state
		 */
		function renderGroupScopes(gid) {
			if (gid !== groupId) {
				groupId = gid
				member = ''
				load()
			}
			if (unsupported) return [context.el('p', { className: 'mcp-hint', textContent: t('mcp', 'Resource restrictions are not available for groups from this source.') })]
			const input = context.el('input', { type: 'text', id: 'mcp-group-scope-member', name: 'mcp-group-scope-member',
				value: member, autocomplete: 'off', spellcheck: false, disabled: context.busy })
			memberInput = input
			input.addEventListener('input', () => { member = input.value.trim() })
			const inspect = context.el('button', { type: 'button', className: 'mcp-link-button', disabled: context.busy,
				textContent: t('mcp', 'Inspect the member’s effective access'), onclick: async () => {
					const target = member, mine = sequence
					if (target === '') { open(gid, 'files'); return }
					try {
						// The saved read uses the same member admission; the inspector then resolves GS-1's actual policy.
						await context.api('GET', '/api/group-scope/files?' + new URLSearchParams({ groupId: gid, memberUid: target }))
						if (mine === sequence && target === member && context.current?.groupId === gid) admin.inspector?.open(target, inspect)
					} catch (error) { context.say(t('mcp', 'The member context could not be validated. Nothing was changed.'), true) }
				} })
			const controls = context.el('div', { className: 'mcp-group-row' }, [
				context.el('label', { className: 'mcp-group-module', htmlFor: input.id, textContent: t('mcp', 'Browse as member') }),
				input, inspect,
			])
			if (rows === null) {
				const message = context.el('p', { className: 'mcp-hint', textContent: failed
					? t('mcp', 'Group resource scopes could not be read. Their state is unknown.') : t('mcp', 'Loading group resource scopes…') })
				if (failed) message.append(context.el('button', { type: 'button', className: 'mcp-link-button',
					textContent: t('mcp', 'Retry reading group scopes'), onclick: () => { load(); context.render() } }))
				return [controls, message]
			}
			return [controls, ...admin.groupScopeRows.render(gid, rows, { el: context.el, moduleName: context.moduleName,
				busy: context.busy, open, labels: {
					scope: t('mcp', 'Resource scope'), unrestricted: t('mcp', 'All resources'), empty: t('mcp', 'Nothing selected'),
					selected: (count) => t('mcp', '{count} selected', { count }),
					noSharing: t('mcp', 'Choosing does not share resources.'), unavailable: t('mcp', 'Not available in this version.'),
				} })]
		}
		context.renderGroupScopes = renderGroupScopes
		window.addEventListener?.('mcp-scope-saved', () => {
			if (context.current?.groupId === groupId) { load(); context.render() }
		})
	}
})((globalThis.window || globalThis).OCA.Mcp.Admin)
