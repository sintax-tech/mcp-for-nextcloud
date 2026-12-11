/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** @param {string} hex CSS hexadecimal color @return {number} WCAG relative luminance */
function relativeLuminance(hex) {
	const rgb = hex.length === 4 ? [...hex.slice(1)].map((digit) => digit.repeat(2)) : hex.slice(1).match(/../g)
	const [red, green, blue] = rgb.map((pair) => {
		const channel = parseInt(pair, 16) / 255
		return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4
	})
	return 0.2126 * red + 0.7152 * green + 0.0722 * blue
}

/**
 * Use the instance accent only when it meets AA for normal text on the actual view background.
 * @param {string|null} accent administrator-defined color
 * @param {string} background view background, in hex
 * @return {string|null} original accent, or null to use the theme's foreground
 */
function accessibleMcpAccent(accent, background) {
	if (typeof accent !== 'string' || !/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(accent)) return null
	const foregroundLuminance = relativeLuminance(accent)
	const backgroundLuminance = relativeLuminance(background)
	const contrast = (Math.max(foregroundLuminance, backgroundLuminance) + 0.05)
		/ (Math.min(foregroundLuminance, backgroundLuminance) + 0.05)
	return contrast >= 4.5 ? accent : null
}

/**
 * Render installation branding from the resource's JSON payload.
 * @param {{name?:string, accent?:string, logo?:string}} branding bundled resource data
 */
function applyMcpBranding(branding) {
	const root = document.documentElement
	const background = getComputedStyle(root).getPropertyValue('--mcp-background').trim()
	const accent = accessibleMcpAccent(branding.accent, background)
	root.style.setProperty('--mcp-accent', accent ?? 'var(--mcp-text)')
	if (typeof branding.accent === 'string' && /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(branding.accent)) {
		root.style.setProperty('--mcp-brand-color', branding.accent)
		root.style.setProperty('--mcp-accent-text', relativeLuminance(branding.accent) > 0.179 ? '#000000' : '#ffffff')
	} else {
		root.style.removeProperty('--mcp-brand-color')
		root.style.removeProperty('--mcp-accent-text')
	}
	const name = document.getElementById('mcp-brand-name')
	name.textContent = branding.name || 'Nextcloud'
	const logo = document.getElementById('mcp-brand-logo')
	const hasLogo = /^data:image\/(?:png|svg\+xml);base64,[a-z0-9+/]+={0,2}$/i.test(branding.logo ?? '')
	name.hidden = hasLogo
	logo.hidden = !hasLogo
	if (hasLogo) {
		logo.alt = name.textContent
		logo.onerror = () => {
			logo.hidden = true
			name.hidden = false
		}
		logo.src = branding.logo
	}
}
