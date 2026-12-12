/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** A label needs a visible letter, number, punctuation mark or symbol. */
function mcpTaskHasVisibleLabel(value) {
	return typeof value === 'string' && /(?![\u2800\p{Default_Ignorable_Code_Point}])[\p{L}\p{N}\p{P}\p{S}]/u.test(value)
}

/** Build a request from the displayed labels, or decline to send them as user text. */
function mcpTaskRequest(action, title, list, translate) {
	const quote = translate('“%s”')
	const delimiters = quote.split('%s')
	const labels = [title, list]
	const unsafe = /[\p{C}\p{Zl}\p{Zp}\p{Default_Ignorable_Code_Point}\u2800\uFFFD]/u
	if (delimiters.length !== 2 || labels.some((label) => !mcpTaskHasVisibleLabel(label)
		|| unsafe.test(label) || delimiters.some((mark) => label.includes(mark)))) return null
	const points = labels.map((label) => Array.from(label))
	const shortened = [
		points[0].length > 120 ? translate('The task title was shortened.') : '',
		points[1].length > 120 ? translate('The list name was shortened.') : '',
	].filter(Boolean)
	const [taskName, listName] = points.map((label) => quote.replace('%s', () => label.length > 120
		? label.slice(0, 119).join('') + '…' : label.join('')))
	const request = action === 'complete'
		? translate('I want to complete the task %1$s in the list %2$s. Show me the plan before completing it.')
		: translate('I want to use the task %1$s in the list %2$s in this conversation.')
	return request.replace(/%([12])\$s/g, (_, index) => index === '1' ? taskName : listName)
		+ (shortened.length ? ' ' + [...shortened, translate('Identify the exact task by UID in the read result.')].join(' ') : '')
}
