/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Register opaque missing-group restrictions beside the existing group summary.
 * @param {object} admin shared administrator registry
 * @return {void}
 */
(function (admin) {
	'use strict'
	admin.modules.groupScope = admin.modules.groupScope || {}
	/** Show saved rules even when no live group can be selected; no member picker is involved.
	 * @param {object} context existing group editor helpers and policy API
	 * @return {void}
	 */
	admin.modules.groupScope.orphans = function (context) {
		const root = context.el('section', { className: 'mcp-note' })
		root.setAttribute('aria-label', t('mcp', 'Restrictions of groups that no longer exist'))
		context.root.after?.(root)
		let page = 1, data = null, failed = false, busy = false, sequence = 0, undo = null
		const endpoint = '/api/group-scope-orphans'
		/** Read a bounded revision-consistent page without substituting empty data after failure.
		 * @return {Promise<void>}
		 */
		async function load() {
			const mine = ++sequence
			data = null
			failed = false
			render()
			try {
				const result = await context.api('GET', endpoint + '?' + new URLSearchParams({ page: String(page) }))
				if (mine !== sequence) return
				if (!Array.isArray(result.items) || typeof result.revision !== 'string' || typeof result.hasMore !== 'boolean') throw new TypeError('Invalid orphan scope summary')
				for (const row of result.items) {
					if (typeof row.groupId !== 'string' || row.groupId === '' || typeof row.module !== 'string'
						|| !Number.isSafeInteger(row.count) || row.count < 0) throw new TypeError('Invalid orphan scope row')
				}
				data = result
			} catch (error) {
				if (mine !== sequence) return
				failed = true
			} finally {
				if (mine === sequence) render()
			}
		}

		/** Persist one explicit removal or shared receipt undo, with no retry of its effect.
		 * @param {object|null} row opaque rule to remove, or null to undo the last removal
		 * @return {Promise<void>}
		 */
		async function change(row) {
			if (busy || (row === null ? !undo : !data)) return
			if (row && !window.confirm(t('mcp', 'Remove the {module} restriction of missing group {group}? It will not return if this GID is recreated. You can undo the saved change.',
				{ module: context.moduleName(row.module), group: row.groupId }, undefined, { escape: false }))) return
			const before = row ? data.revision : undo.revision
			const body = row ? { groupId: row.groupId, module: row.module, expectedRevision: before }
				: { receiptId: undo.receiptId, expectedRevision: before }
			busy = true
			render()
			try {
				const result = await context.api(row ? 'DELETE' : 'POST', row ? endpoint : '/api/grants/undo', body)
				if (typeof result.revision !== 'string' || (row && typeof result.changed !== 'boolean')) throw new Error('unconfirmed')
				undo = null
				if (row && result.changed && result.receiptId) {
					const offer = { receiptId: result.receiptId, revision: result.revision, expired: false, hover: false, focus: false }
					undo = offer
					setTimeout(() => { offer.expired = true; expire(offer) }, 10000)
				}
				window.dispatchEvent(new CustomEvent('mcp-revision-moved', { detail: { from: before, to: result.revision } }))
				context.say(row ? t('mcp', 'Missing-group restriction removed.') : t('mcp', 'Change undone.'))
			} catch (error) {
				context.say(t('mcp', 'The change could not be confirmed. Check the saved restrictions before trying another change.'), true)
			} finally {
				busy = false
				await load()
			}
		}

		/** Build only GID, family, count and existing policy controls, outside the grants fieldset.
		 * @return {void}
		 */
		function render() {
			root.hidden = Boolean(page === 1 && data && data.items.length === 0 && !data.hasMore && !undo && !failed)
			root.setAttribute('aria-busy', String(busy || (!data && !failed)))
			const nodes = [context.el('h3', { textContent: t('mcp', 'Restrictions of groups that no longer exist') })]
			if (!data) {
				nodes.push(context.el('p', { className: 'mcp-hint', textContent: failed
					? t('mcp', 'Missing-group restrictions could not be read. Their state is unknown.') : t('mcp', 'Loading missing-group restrictions…') }))
				if (failed) nodes.push(context.el('button', { type: 'button', className: 'mcp-link-button',
					textContent: t('mcp', 'Retry reading missing-group restrictions'), onclick: load, disabled: busy }))
			} else {
				if (data.items.length === 0) nodes.push(context.el('p', { className: 'mcp-hint', textContent: t('mcp', 'No missing-group restrictions on this page of saved rules.') }))
				for (const row of data.items) {
					nodes.push(context.el('div', { className: 'mcp-group-row' }, [
						context.el('span', { className: 'mcp-group-module', textContent: row.groupId }),
						context.el('span', { textContent: t('mcp', '{module}: {count} selected', { module: context.moduleName(row.module), count: row.count }, undefined, { escape: false }) }),
						context.el('button', { type: 'button', className: 'mcp-link-button', textContent: t('mcp', 'Remove restriction'), disabled: busy, onclick: () => change(row) }),
					]))
				}
				nodes.push(context.el('p', { className: 'mcp-hint', textContent: t('mcp', 'These restrictions remain saved and apply again if the same GID is recreated. Removing a restriction does not grant access or share resources.') }))
				nodes.push(context.el('button', { type: 'button', textContent: t('mcp', 'Previous'), disabled: busy || page <= 1, onclick: () => { page--; load() } }),
					context.el('button', { type: 'button', textContent: t('mcp', 'Next'), disabled: busy || !data.hasMore, onclick: () => { page++; load() } }))
			}
			if (undo) {
				const offer = undo
				const button = context.el('button', { type: 'button', textContent: t('mcp', 'Undo'), disabled: busy, onclick: () => change(null) })
				for (const [event, key, value] of [['mouseenter', 'hover', true], ['mouseleave', 'hover', false], ['focus', 'focus', true], ['blur', 'focus', false]]) {
					button.addEventListener(event, () => { offer[key] = value; if (!value) expire(offer) })
				}
				nodes.push(button)
			}
			root.replaceChildren(...nodes)
		}
		/** Remove an expired receipt control only when neither focus nor pointer holds it.
		 * @param {object} offer exact receipt offer being expired
		 * @return {void}
		 */
		function expire(offer) {
			if (undo === offer && offer.expired && !offer.hover && !offer.focus) { undo = null; render() }
		}
		window.addEventListener?.('mcp-group-policy-saved', load)
		load()
	}
})((globalThis.window || globalThis).OCA.Mcp.Admin)
