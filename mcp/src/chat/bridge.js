/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Connect a packaged view to its sandbox parent with MCP Apps JSON-RPC.
 * Each view explicitly lists the read-only server tools it can invoke.
 * @param {{name: string, version: string, tools: string[], onContext: Function, onInput?: Function, onResult?: Function, onCancel?: Function, onTeardown?: Function}} view
 * @return {{connect: Function, callTool: Function, sendMessage: Function, updateModelContext: Function, openLink: Function}}
 */
function createMcpAppBridge(view) {
	const host = window.parent
	const allowedTools = new Set(view.tools)
	const pending = new Map()
	let nextId = 0
	let connected = false
	let hostContext = {}
	let resizeObserver

	/** @param {object} payload JSON-RPC fields */
	function send(payload) {
		// The sandbox proxy may have an opaque origin. Receive messages only from that exact window.
		host.postMessage({ jsonrpc: '2.0', ...payload }, '*')
	}

	/** @param {string} method JSON-RPC method @param {object} params request parameters @return {Promise<object>} */
	function request(method, params) {
		if (method !== 'ui/initialize' && !connected) {
			return Promise.reject(new Error('MCP Apps bridge is disconnected'))
		}
		const id = ++nextId
		return new Promise((resolve, reject) => {
			const timer = window.setTimeout(() => {
				pending.delete(id)
				reject(new Error('MCP Apps host did not respond'))
			}, 10000)
			pending.set(id, { resolve, reject, timer })
			try {
				send({ id, method, params })
			} catch (error) {
				window.clearTimeout(timer)
				pending.delete(id)
				reject(error)
			}
		})
	}

	/** @param {object} patch initial context or changed host context fields */
	function updateContext(patch) {
		hostContext = { ...hostContext, ...patch }
		view.onContext(hostContext)
	}

	/** Disconnect the transport and settle any outstanding requests. */
	function close() {
		connected = false
		window.removeEventListener('message', receive)
		resizeObserver?.disconnect()
		for (const { reject, timer } of pending.values()) {
			window.clearTimeout(timer)
			reject(new Error('MCP Apps bridge closed'))
		}
		pending.clear()
	}

	/** @param {MessageEvent} event message from the sandbox proxy */
	function receive(event) {
		const message = event.data
		if (event.source !== host || message?.jsonrpc !== '2.0') return
		if (typeof message.method !== 'string') {
			const call = pending.get(message.id)
			if (!call || (!Object.hasOwn(message, 'result') && !Object.hasOwn(message, 'error'))) return
			window.clearTimeout(call.timer)
			pending.delete(message.id)
			if (Object.hasOwn(message, 'error')) {
				call.reject(new McpAppHostRejection('MCP Apps host rejected the request'))
			} else {
				call.resolve(message.result)
			}
			return
		}
		if (!connected) return
		if (Object.hasOwn(message, 'id')) {
			if (message.method === 'ui/resource-teardown' || message.method === 'ping') {
				send({ id: message.id, result: {} })
				if (message.method === 'ui/resource-teardown') {
					close()
					view.onTeardown?.()
				}
			} else {
				send({ id: message.id, error: { code: -32601, message: 'Method not found' } })
			}
			return
		}
		switch (message.method) {
		case 'ui/notifications/host-context-changed':
			updateContext(message.params)
			break
		case 'ui/notifications/tool-input':
			view.onInput?.(message.params?.arguments)
			break
		case 'ui/notifications/tool-result':
			view.onResult?.(message.params)
			break
		case 'ui/notifications/tool-cancelled':
			view.onCancel?.(message.params)
			break
		}
	}

	/** @return {Promise<object>} initialize result including the host capabilities */
	async function connect() {
		if (host === window) throw new Error('MCP Apps host is unavailable')
		window.addEventListener('message', receive)
		try {
			const result = await request('ui/initialize', {
				protocolVersion: '2026-01-26',
				appInfo: { name: view.name, version: view.version },
				appCapabilities: { availableDisplayModes: ['inline'] },
			})
			if (result?.protocolVersion !== '2026-01-26') {
				throw new Error('Unsupported MCP Apps version')
			}
			updateContext(result.hostContext)
			connected = true
			send({ method: 'ui/notifications/initialized' })
			if (typeof ResizeObserver === 'function') {
				resizeObserver = new ResizeObserver(() => {
					const { width, height } = document.body.getBoundingClientRect()
					send({ method: 'ui/notifications/size-changed', params: { width: Math.ceil(width), height: Math.ceil(height) } })
				})
				resizeObserver.observe(document.body)
			}
			return result.hostCapabilities
		} catch (error) {
			close()
			throw error
		}
	}

	return {
		connect,
		callTool(name, args = {}) {
			if (!allowedTools.has(name)) return Promise.reject(new Error('Tool is unavailable to this view'))
			return request('tools/call', { name, arguments: args })
		},
		sendMessage(content) {
			return request('ui/message', { role: 'user', content })
		},
		openLink(url) {
			return request('ui/open-link', { url })
		},
		updateModelContext(context) {
			return request('ui/update-model-context', context)
		},
	}
}

/** The host explicitly refused the request. Transport failures leave delivery uncertain. */
class McpAppHostRejection extends Error {}
