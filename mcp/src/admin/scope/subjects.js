/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Attach explicit group subjects to the existing scope drawer, never replacing a GID with a UID.
 * @param {object} admin shared administrator registry
 * @return {void}
 */
(function (admin) {
	'use strict'
	admin.modules.scope = admin.modules.scope || {}
	/** Reuse the drawer's collection, save and undo flow with a separately validated member context.
	 * @param {object} context composed scope drawer
	 * @return {void}
	 */
	admin.modules.scope.subjects = function (context) {
		context.groupId = null
		const userPath = context.scopePath
		const request = context.api
		const openUser = context.openUser
		const save = context.saveModule
		const userEmptyText = context.emptyText
		context.emptyText = (module) => context.groupId === null ? userEmptyText(module)
			: t('mcp', 'Nothing selected: this group restriction denies resources of this module to every member.')
		context.scopePath = (module, suffix = '') => context.groupId === null ? userPath(module, suffix)
			: '/api/group-scope/' + module + suffix
		context.api = (method, path, query, body) => {
			if (path.startsWith('/api/group-scope/')) {
				if (method === 'GET') query = { ...query, groupId: context.groupId, memberUid: context.uid }
				else body = { ...body, groupId: context.groupId, memberUid: context.uid }
			}
			return request(method, path, query, body)
		}
		context.openUser = (uid, module) => {
			context.groupId = null
			context.form.hidden = false
			return openUser(uid, module)
		}

		/** Open the same drawer on an explicit group and member; the server checks the member on every read.
		 * @param {string} gid exact native group ID
		 * @param {string} member explicit navigation user ID, never persisted
		 * @param {string} module family whose tab opens
		 * @param {HTMLElement} trigger control that receives focus on close
		 * @return {Promise<boolean>} whether opening was accepted
		 */
		async function openGroup(gid, member, module, trigger) {
			if (typeof gid !== 'string' || gid === '' || typeof member !== 'string' || member === '' || !context.mayReplace()) return false
			context.openDrawer(trigger)
			context.groupId = gid
			context.form.hidden = true
			context.userInput.value = member
			await context.loadSubject(member, module)
			return true
		}

		/** Preview the group proposal before confirming it through the existing save/receipt implementation.
		 * @param {object} state current module draft and read revision
		 * @return {Promise<void>}
		 */
		context.saveModule = async (state) => {
			if (context.groupId === null) return save(state)
			if (state.saving || !context.current(state)) return
			const gid = context.groupId
			const fingerprint = () => JSON.stringify([state.mode, state.items.map((item) => item.id).sort()])
			const previewedDraft = fingerprint()
			const body = state.mode === 'unrestricted' ? { expectedRevision: state.revision, mode: state.mode }
				: { expectedRevision: state.revision, mode: state.mode, items: state.items.map((item) => item.id) }
			state.saving = true
			context.rerender(state)
			try {
				const preview = await context.api('POST', context.scopePath(state.module, '/preview'), null, body)
				if (!context.current(state)) return
				if (fingerprint() !== previewedDraft) {
					context.note(state, t('mcp', 'The selection changed while the preview was loading. Review and save again.'), true)
					return
				}
				const selected = preview.proposed.mode === 'unrestricted' ? t('mcp', 'All resources') : String(preview.proposed.count)
				const excluded = state.items.filter((item) => item.excluded).length
				const accepted = window.confirm(t('mcp', 'Apply the resource scope to group {group}? Selected: {count}. Excluded selections: {excluded}. Each member remains limited by their own access and other restrictions. Choosing does not share resources. You can undo the saved change.',
					{ group: gid, count: selected, excluded }, undefined, { escape: false }))
				state.saving = false
				if (accepted) await save(state)
			} catch (error) {
				if (!context.current(state)) return
				state.saving = false
				await context.saveFailed(state, error)
			} finally {
				if (context.current(state)) {
					state.saving = false
					context.rerender(state)
				}
			}
		}
		admin.scope.openGroup = openGroup
	}
})((globalThis.window || globalThis).OCA.Mcp.Admin)
