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
	const locales = { pt: 'pt-BR', es: 'es', de: 'de' }
	const locale = Object.hasOwn(locales, language) ? locales[language] : 'en'
	const translate = (text) => dictionary[locale]?.[text] || text
	const root = document.documentElement
	root.lang = locale
	if (context.theme === 'light' || context.theme === 'dark') {
		root.dataset.theme = context.theme
	} else {
		root.dataset.theme = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'
	}
	const variables = context.styles?.variables
	for (const token of ['--font-sans', '--font-text-md-size', '--font-text-md-line-height', '--font-heading-sm-size', '--border-radius-sm']) {
		const value = variables?.[token]
		if (typeof value === 'string') root.style.setProperty(token, value)
		else root.style.removeProperty(token)
	}
	for (const node of document.querySelectorAll('[data-i18n]')) {
		const text = translate(node.dataset.i18n)
		if (node.dataset.i18nAttribute) node.setAttribute(node.dataset.i18nAttribute, text)
		else node.textContent = text
	}
	document.title = document.getElementById('mcp-view-title').textContent
	return translate
}
