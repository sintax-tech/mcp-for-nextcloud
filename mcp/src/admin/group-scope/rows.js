/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Define detached group-scope rows; no startup, request or policy effect is registered here.
 * @param {object} admin shared administrator namespace
 * @return {void}
 */
(function (admin) {
	'use strict'

	/** Validate the whole saved summary before creating any row or retaining a click target.
	 * @param {string} groupId exact GID currently open in the group editor
	 * @param {object[]} rows complete group presentation rows from a successful read
	 * @return {void}
	 * @throws {TypeError} when the read is malformed or belongs to another group
	 */
	function validate(groupId, rows) {
		if (typeof groupId !== 'string' || groupId === '' || !Array.isArray(rows) || rows.length === 0) throw new TypeError('Invalid group scope rows')
		const seen = new Set()
		for (const row of rows) {
			if (!row || row.subjectType !== 'group' || row.groupId !== groupId || typeof row.module !== 'string'
				|| !/^[a-z][a-z_]*$/.test(row.module) || seen.has(row.module) || typeof row.active !== 'boolean'
				|| !(row.mode === 'unrestricted' && row.count === null
					|| row.mode === 'restricted' && Number.isSafeInteger(row.count) && row.count >= 0)) {
				throw new TypeError('Invalid group scope rows')
			}
			seen.add(row.module)
		}
	}

	/** Build additional rows using existing group-editor DOM classes, without changing grant controls.
	 * Text and opening the editor are supplied by the future adapter; there is no route or activation fallback.
	 * @param {string} groupId exact GID currently open in the group editor
	 * @param {object[]} rows saved restriction metadata, never effective access
	 * @param {object} view existing el/moduleName helpers, translated labels, busy state and explicit open callback
	 * @return {HTMLElement[]} detached rows; callers own their placement and lifecycle
	 */
	function render(groupId, rows, view) {
		validate(groupId, rows)
		return rows.map((row) => {
			const summary = row.mode === 'unrestricted' ? view.labels.unrestricted
				: row.count === 0 ? view.labels.empty : view.labels.selected(row.count)
			const button = view.el('button', { type: 'button', className: 'mcp-link-button', textContent: summary,
				disabled: Boolean(view.busy) || !row.active })
			button.setAttribute('aria-label', view.moduleName(row.module) + ': ' + view.labels.scope + ': ' + summary)
			button.addEventListener('click', () => {
				if (!button.disabled) view.open(groupId, row.module)
			})
			return view.el('div', { className: 'mcp-group-row' }, [
				view.el('span', { className: 'mcp-group-module', textContent: view.moduleName(row.module) + ': ' + view.labels.scope }),
				button,
				view.el('span', { className: 'mcp-hint', textContent: row.active ? view.labels.noSharing : view.labels.unavailable }),
			])
		})
	}

	admin.groupScopeRows = { render }
})((globalThis.window || globalThis).OCA.Mcp.Admin)
