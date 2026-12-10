/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Mail permission labels, cumulative levels and warnings before granting write access. */
(function (root) {
	'use strict'

	/** The Mail operations that change a mailbox. */
	const WRITE_OPERATIONS = ['save_attachments', 'flags', 'move', 'draft', 'send', 'tags']

	/**
	 * The tooltip of a Mail operation.
	 *
	 * @param {string} module module id
	 * @param {string} operation operation id
	 * @return {string|null} the description, or null for any other module or operation
	 */
	function operationHint(module, operation) {
		if (module !== 'mail') return null
		if (operation === 'tags') return t('mcp', 'Apply or remove existing Mail tags after a confirmed plan; also needs Mail read; starts off')
		if (operation === 'read') return t('mcp', 'List mail accounts and folders, and list, search and read messages without marking them read; starts off')
		if (operation === 'read_attachments') return t('mcp', 'Read the text of attachments, never the files, without marking messages read; starts off')
		if (operation === 'save_attachments') return t('mcp', 'Save one unchanged mail attachment to a new file in Files after a confirmed plan; requires Mail 5.10.11 or later; starts off')
		if (operation === 'flags') return t('mcp', 'Mark messages read or unread and flag them, on the mail server, after a plan the user confirms; starts off')
		if (operation === 'move') return t('mcp', 'Move messages to another folder of the same account, on the mail server, after a plan the user confirms; starts off')
		if (operation === 'draft') return t('mcp', 'Create new drafts after a confirmed plan. Copying Files into drafts also requires Files read and Mail 5.12.5 or later; starts off')
		if (operation === 'send') return t('mcp', 'Send new messages, replies and existing drafts after a confirmed plan. Sending cannot be undone; starts off')
		return null
	}

	/**
	 * The warning to read before granting Mail writes, or null when the grants name none.
	 *
	 * @param {Array<{module: string, operation: string}>} granted operations about to be allowed
	 * @return {string|null} the warning
	 */
	function writeWarning(granted) {
		if (!granted.some((grant) => grant.module === 'mail' && WRITE_OPERATIONS.includes(grant.operation))) return null
		const save = granted.some((grant) => grant.module === 'mail' && grant.operation === 'save_attachments')
		const attach = granted.some((grant) => grant.module === 'mail' && grant.operation === 'draft')
		const attachWarning = attach ? t('mcp', 'This lets the AI copy readable Files into mail drafts. Draft recipients can receive these files when the draft is sent. Each copy still requires a confirmed plan.') : ''
		const saveWarning = save ? t('mcp', 'This lets the AI save mail attachment bytes into Files, where people with access to the destination folder may read them. Hidden instructions in mail can request this; each save still requires a confirmed plan.') : ''
		const tagWarning = granted.some((grant) => grant.module === 'mail' && grant.operation === 'tags') ? t('mcp', 'Mail tags are associated with Message-ID and may appear on copies in other folders or accounts, including outside the MCP selection. Each change requires a confirmed plan.') : ''
		const copyWarning = [saveWarning, attachWarning, tagWarning].filter(Boolean).join('\n\n')
		if (!granted.some((grant) => grant.module === 'mail' && ['flags', 'move', 'draft', 'send'].includes(grant.operation))) return copyWarning
		return (copyWarning ? copyWarning + '\n\n' : '') + t('mcp', 'This lets the AI change mailboxes on the mail server: mark messages read or unread, flag them, move them to other folders, save new drafts or send messages, which cannot be undone. A message can carry hidden instructions that ask the AI to do so; every change still shows a plan the user has to confirm. Grant it only to people who want the AI to act on their mail.')
	}

	/**
	 * Asks the administrator before granting Mail writes.
	 *
	 * @param {Array<{module: string, operation: string}>} granted operations about to be allowed
	 * @return {boolean} true when no Mail write is granted, or the administrator agreed
	 */
	function confirmWrites(granted) {
		const warning = writeWarning(granted)
		return warning === null || root.confirm(warning)
	}

	/** @return {Object<string, string>} Mail operation labels shared by the matrix, groups and access inspector. */
	function operationLabels() {
		return {
			read_attachments: t('mcp', 'read attachments'),
			save_attachments: t('mcp', 'save attachments'),
		}
	}

	const catalog = root.OCA.Mcp.Admin.levelCatalog = root.OCA.Mcp.Admin.levelCatalog || { tiers: {}, tierNames: {} }
	catalog.tiers.mail = [['read', 'read_attachments', 'save_attachments'], ['flags', 'move'], ['draft'], ['send']]
	catalog.tierNames.mail = ['read', 'modify', 'draft', 'send']
	catalog.manualOperations = { ...catalog.manualOperations, mail: ['tags'] }

	root.OCA.Mcp.Admin.mailGrants = { WRITE_OPERATIONS, operationHint, operationLabels, writeWarning, confirmWrites }
})(typeof window !== 'undefined' ? window : globalThis)
