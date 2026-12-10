/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Apply the host's locale and light or dark theme to a packaged view.
 * @param {object} context latest host context
 * @param {object} dictionary translations of the view's strings by locale
 * @return {Function} translator for text created after mounting
 */
function applyMcpAppContext(context, dictionary) {
	const requested = typeof context.locale === 'string' ? context.locale.toLowerCase().replaceAll('_', '-') : ''
	const language = requested.split('-')[0]
	const locale = { pt: 'pt-BR', es: 'es', de: 'de' }[language] || 'en'
	const translate = (text) => dictionary[locale]?.[text] || text
	const root = document.documentElement
	root.lang = locale
	if (context.theme === 'light' || context.theme === 'dark') {
		root.dataset.theme = context.theme
	} else {
		delete root.dataset.theme
	}
	for (const node of document.querySelectorAll('[data-i18n]')) {
		node.textContent = translate(node.dataset.i18n)
	}
	document.title = document.getElementById('mcp-view-title').textContent
	return translate
}
