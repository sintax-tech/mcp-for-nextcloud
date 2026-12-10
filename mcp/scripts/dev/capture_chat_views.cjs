/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'

const { readFileSync, writeFileSync } = require('node:fs')
const { join } = require('node:path')
const { chromium } = require('playwright-core')
const { PNG } = require('pngjs')
const plans = require('../../tests/fixtures/chat-plan/examples.json')
const { agendaFixture } = require('../../tests/Frontend/fixtures/calendar-availability.cjs')
const files = require('../../tests/Frontend/fixtures/files-browser.cjs')

const width = 720
const reference = new Date('2026-12-10T12:00:00Z')
const agenda = agendaFixture(reference)
const contracts = '/Contracts'
const proposal = 'Proposal & revision #02.docx'
const imageName = 'Facade.png'
const proposalPath = `${contracts}/${proposal}`
const filePage = files.folder(contracts, [
	{ ...files.imageFile, path: `${contracts}/${imageName}`, name: imageName },
	{ ...files.textFile, path: proposalPath, name: proposal },
])
const filePreview = {
	content: [{
		...files.textPreview.content[0],
		text: 'Service proposal\n\nScope\nReview the presentation materials and deliver the final files in two formats.\n\nTimeline\nTen business days after the proposal is approved.',
	}],
}
const views = {
	plan: { arguments: {}, result: plans['text-edit'] },
	availability: { arguments: agenda.arguments, result: agenda.result },
	files: {
		arguments: { path: contracts },
		result: filePage,
		preview: { path: proposalPath, result: filePreview },
	},
}

/** Emulate the MCP Apps host. The sandbox only receives generic fixture replies. */
function mount({ html, theme, fixture }) {
	const frame = document.createElement('iframe')
	frame.title = 'MCP Apps view'
	frame.setAttribute('sandbox', 'allow-scripts')
	frame.style.cssText = 'display:block;width:100%;height:900px;border:0'
	window.addEventListener('message', (event) => {
		const { source, data } = event
		if (source !== frame.contentWindow || data?.jsonrpc !== '2.0') return
		const send = (message) => source.postMessage({ jsonrpc: '2.0', ...message }, '*')
		switch (data.method) {
		case 'ui/initialize':
			send({ id: data.id, result: {
				protocolVersion: '2026-01-26',
				hostCapabilities: { serverTools: {} },
				hostContext: { theme, locale: 'en-US' },
			} })
			break
		case 'ui/notifications/initialized':
			send({ method: 'ui/notifications/tool-input', params: { arguments: fixture.arguments } })
			send({ method: 'ui/notifications/tool-result', params: fixture.result })
			break
		case 'tools/call':
			if (fixture.preview && data.params.name === 'files_read' && data.params.arguments.path === fixture.preview.path) {
				send({ id: data.id, result: fixture.preview.result })
			} else {
				send({ id: data.id, error: { code: -32601, message: 'No fixture for this tool call' } })
			}
			break
		}
	})
	document.body.style.margin = '0'
	frame.srcdoc = html
	document.body.append(frame)
}

async function capture(browser, view, theme, fixture, output) {
	const context = await browser.newContext({
		viewport: { width, height: 900 }, deviceScaleFactor: 1, timezoneId: 'UTC', locale: 'en-US',
	})
	try {
		await context.route('**/*', (route) => route.abort())
		const page = await context.newPage()
		await page.clock.setFixedTime(reference)
		const bundle = readFileSync(join(__dirname, '../../js', `mcp-chat-${view}.html`), 'utf8')
		const brandingSlot = 'id="mcp-branding">{}'
		if (!bundle.includes(brandingSlot)) throw new Error(`Missing branding slot in ${view} bundle`)
		const html = bundle.replace(brandingSlot, 'id="mcp-branding">' + JSON.stringify(agenda.branding))
		await page.evaluate(mount, { html, theme, fixture })

		const frame = page.frameLocator('iframe')
		if (view === 'availability') {
			await frame.locator('.mcp-slot[data-status="free"]').first().waitFor()
		}
		if (view === 'files') {
			await frame.locator('#mcp-files-entries button').filter({ hasText: proposal }).click()
			await frame.locator('#mcp-files-text').waitFor()
		}
		const main = frame.locator('main')
		await main.waitFor()
		await main.evaluate(async (element) => { await element.ownerDocument.fonts.ready })

		const screenshot = await frame.locator('body').screenshot({ animations: 'disabled', caret: 'hide', scale: 'css' })
		const pixels = PNG.sync.read(screenshot)
		if (pixels.width !== width) throw new Error(`Unexpected capture width for ${view}: ${pixels.width}`)
		const compressed = PNG.sync.write(pixels, { colorType: 2, deflateLevel: 9 })
		const image = compressed.length < screenshot.length ? compressed : screenshot
		const name = `${view}-${theme}.png`
		writeFileSync(join(output, name), image)
		console.log(`${name} ${pixels.width}×${pixels.height} ${image.length} bytes`)
	} finally {
		await context.close()
	}
}

async function main() {
	const output = process.argv[2]
	if (!output) throw new Error('Pass the directory for the PNG files')
	const browser = await chromium.launch()
	try {
		for (const [view, fixture] of Object.entries(views)) {
			for (const theme of ['light', 'dark']) {
				await capture(browser, view, theme, fixture, output)
			}
		}
	} finally {
		await browser.close()
	}
}
main().catch((error) => {
	console.error(error)
	process.exitCode = 1
})
