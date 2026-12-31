/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
/** Register the inspector wording unit on the shared app namespace.
 * @param {object} admin app registry
 * @return {void} registers the focused operations
 */
(function (admin) {
	'use strict'

	admin.modules.inspector = admin.modules.inspector || {}
	/** Attach translated access decisions, blocking gates and inheritance explanations.
	 * @param {object} context inspector controls, live request sequences and attached presentation operations
	 * @return {void}
	 */
	admin.modules.inspector.wording = function (context) {
		/** Resolve the translated module label, falling back to its catalog ID.
		 * @param {string} module catalog module ID
		 * @return {string}
		 */
		function moduleName(module) {
			return { ...window.OCA.Mcp.Admin.routineGrants?.moduleLabels(), files: t('mcp', 'Files'), notes: t('mcp', 'Notes'), deck: t('mcp', 'Deck'), calendar: t('mcp', 'Calendar'), contacts: t('mcp', 'Contacts'), tasks: t('mcp', 'Tasks'), talk: t('mcp', 'Talk'), people: t('mcp', 'People'), logs: t('mcp', 'Server log'), mail: t('mcp', 'Mail'), tables: t('mcp', 'Tables'), forms: t('mcp', 'Forms'), activity: t('mcp', 'Activity'), polls: t('mcp', 'Polls'), collectives: t('mcp', 'Collectives') }[module] || module
		}

		/** Resolve the translated operation label, falling back to its catalog ID.
		 * @param {string} operation catalog operation ID
		 * @return {string}
		 */
		function operationName(operation) {
			return { ...window.OCA.Mcp.Admin.pollsGrants?.operationLabels(), ...window.OCA.Mcp.Admin.routineGrants?.operationLabels(), ...window.OCA.Mcp.Admin.mailGrants?.operationLabels(), schema: t('mcp', 'schema'), settings: t('mcp', 'manage form settings'), 'collective.create': t('mcp', 'create collectives'), members: t('mcp', 'manage members'), results: t('mcp', 'results'), read: t('mcp', 'read'), edit: t('mcp', 'edit'), create: t('mcp', 'create'), move: t('mcp', 'move'), move_across: t('mcp', 'move across storages'), delete: t('mcp', 'delete'), import_file: t('mcp', 'add rows from files'), transfer: t('mcp', 'transfer'), 'file.initialize': t('mcp', 'file conversations'), reply: t('mcp', 'reply'), attach: t('mcp', 'attach'), quote: t('mcp', 'quote'), share: t('mcp', 'share'), link: t('mcp', 'link'), restore: t('mcp', 'restore'), flags: t('mcp', 'flags'), draft: t('mcp', 'draft'), send: t('mcp', 'send') }[operation] || operation
		}

		/** The first check that blocks, by the code of the effective access (EffectiveResult::blockingGate).
		 * @param {string} gate effective access blocking gate code
		 * @param {string} [module] module whose capability blocked access
		 * @return {string}
		 */
		function gateText(gate, module) {
			const capability = context.shown?.capabilityReasons?.[module]
			const version = capability?.code === gate ? capability.version : undefined
			if (gate === 'activity_version' && version) {
				return t('mcp', 'Activity {version} is outside the supported range: {minimum} or later, below {exclusiveMaximum}.', {
					version, minimum: capability.minimum, exclusiveMaximum: capability.exclusiveMaximum,
				})
			}
			if (gate === 'tables_version' && version) {
				const versions = capability.supportedVersions
				return versions?.length
					? t('mcp', 'Tables {version} does not support schema, sharing, deletion and file importing tools in MCP for Cloud on this server. Supported versions: {versions}.', { version, versions: versions.join(', ') })
					: t('mcp', 'Tables {version} does not support schema, sharing, deletion and file importing tools in MCP for Cloud on this server. No Tables versions are supported for these tools on this server.', { version })
			}
			if (gate === 'tables_import_version' && version && capability.supportedVersions?.length) {
				return t('mcp', 'Tables {version} does not support importing files in MCP for Cloud. Supported versions: {versions}.', { version, versions: capability.supportedVersions.join(', ') })
			}
			if (gate === 'forms_version' && version) {
				const versions = capability.supportedVersions
				if (capability.operations?.includes('delete') && capability.operations.every((operation) => ['share', 'link', 'delete'].includes(operation)) && versions?.length) {
					return t('mcp', 'Forms {version} does not support sharing or deletion tools in MCP for Cloud on this server. Supported versions: {versions}.', { version, versions: versions.join(', ') })
				}
				if (capability.operations?.length && capability.operations.every((operation) => operation === 'share' || operation === 'link') && versions?.length) {
					return t('mcp', 'Forms {version} does not support sharing tools in MCP for Cloud on this server. Supported versions: {versions}.', { version, versions: versions.join(', ') })
				}
				return versions?.length
					? t('mcp', 'Forms {version} does not support creation and editing tools in MCP for Cloud on this server. Supported versions: {versions}.', { version, versions: versions.join(', ') })
					: t('mcp', 'Forms {version} does not support creation and editing tools in MCP for Cloud on this server. No Forms versions are supported for these tools on this server.', { version })
			}
			return {
				account: t('mcp', 'The account does not exist or is disabled.'),
				service: t('mcp', 'The MCP service is switched off.'),
				eligibility: t('mcp', 'The user may not connect to MCP.'),
				eligibility_unknown: t('mcp', 'Unknown: whether the user may connect depends on a group whose policy cannot be confirmed now.'),
				connection: t('mcp', 'The user has not switched on their MCP connection.'),
				app: t('mcp', 'The app of this module is not available to the user.'),
				news_version: version ? t('mcp', 'MCP for Cloud does not support News {version}.', { version })
					: t('mcp', 'MCP for Cloud does not support the installed News version.'),
				news_api: t('mcp', 'The installed News app does not provide the required article API.'),
				activity_unavailable: t('mcp', 'The Activity app is not installed or is disabled.'),
				activity_api: t('mcp', 'The installed Activity app does not provide the required API.'),
				activity_capability_unknown: t('mcp', 'The Activity app compatibility could not be checked.'),
				deck_label_alignment_api: t('mcp', 'The installed Deck app does not provide the required cross-board label API.'),
				deck_board_clone_api: t('mcp', 'The installed Deck app does not provide the required board duplication API.'),
				deck_board_edit_api: t('mcp', 'The installed Deck app does not provide the required board editing API.'),
				deck_trash_api: t('mcp', 'The installed Deck app does not provide the required archive or trash API.'),
				deck_tools_api: t('mcp', 'The installed Deck app does not provide the native API required by these tools.'),
				deck_members_api: t('mcp', 'The installed Deck app does not provide the required board membership API.'),
				mail_profile_deferred: t('mcp', 'These tools are not yet available with Mail 6.0.1.'),
				mail_profile_unsupported: t('mcp', 'The installed Mail version or native API does not match a supported profile.'),
				mail_flags_batch_api: t('mcp', 'The installed Mail app does not provide what marking several messages at once needs.'),
				tables_capability_unknown: t('mcp', 'The Tables app compatibility could not be confirmed.'),
				tables_application_version: t('mcp', 'Tables applications are available with Tables 2.5.0 on supported Nextcloud servers.'),
				tables_application_api: t('mcp', 'The installed Tables app does not provide the required application API.'),
				tables_row_batch_api: t('mcp', 'The installed Tables app does not provide what creating a list of rows needs.'),
				tables_share_access_api: t('mcp', 'The installed Tables app does not match the native API for inspecting or updating shares.'),
				tables_share_access_version: t('mcp', 'Tables 2.5.0 is needed to list or update shares.'),
				tables_relation_api: t('mcp', 'The installed Tables app does not match the native API for relation columns.'),
				tables_relation_version: t('mcp', 'Relation columns need Tables 2.4.0 or 2.5.0, which check the access to the related table.'),
				tables_import_version: t('mcp', 'The installed Tables version does not support importing files in MCP for Cloud.'),
				tables_version: t('mcp', 'The installed Tables version does not support schema, sharing, deletion and file importing tools in MCP for Cloud.'),
				forms_clone_version: t('mcp', 'Forms duplication is available on Forms 5.5.2.'),
				forms_analysis_version: t('mcp', 'Summaries and exports are available on Forms 5.4.6 and 5.5.2.'),
				forms_capability_unknown: t('mcp', 'The Forms app compatibility could not be checked.'),
				logs_available: t('mcp', 'The server log cannot be read on this instance.'),
				logs_role: t('mcp', 'The user does not have the role needed to read the server log.'),
				grant_fold: t('mcp', 'The permission migration must finish before this module can be used.'),
				grant: t('mcp', 'Not granted.'),
				grant_unknown: t('mcp', 'Unknown: the grant depends on a group whose policy cannot be confirmed now.'),
				resource_scope: t('mcp', 'Outside the resource scope of this user.'),
				resource_scope_unknown: t('mcp', 'Unknown: the resource scope of this user cannot be read.'),
			}[gate] || gate
		}

		/**
		 * Where one operation's value comes from, in words. An individual value that only repeats what the person inherits
		 * says what it repeats, as the matrix does.
		 * @param {object} row grant row returned by the API
		 * @return {string}
		 */
		function grantText(row) {
			const kind = context.kinds?.get(row.module + '/' + row.operation)
			if (kind?.kind === 'redundant' && kind.after) {
				return context.sourceText(kind.after) + ' — ' + t('mcp', 'also set for this person, with the same value')
			}
			return context.sourceText(row.grant)
		}

		/** Describe a grant's source and contributing group IDs.
		 * @param {object} grant grant source, allowed value and contributing groups
		 * @return {string}
		 */
		function sourceText(grant) {
			const groups = (grant.groupIds || []).join(', ')
			return {
				individual_allow: t('mcp', 'Individual: allowed'),
				individual_deny: t('mcp', 'Individual: denied'),
				module_deny: t('mcp', 'Denied for the whole module'),
				group: t('mcp', 'Group: {groups}', { groups }),
				default: t('mcp', 'Default'),
				invalid: t('mcp', 'Invalid stored value (denied)'),
				unknown: t('mcp', 'Group awaiting confirmation: {groups}', { groups }),
			}[grant.source] || grant.source
		}

		/** Translate an allowed, blocked or unknown effective access decision.
		 * @param {boolean|null} allowed effective access decision, null when it cannot be confirmed
		 * @return {string}
		 */
		function resultText(allowed) {
			return allowed === true ? t('mcp', 'Allowed') : allowed === false ? t('mcp', 'Blocked') : t('mcp', 'Unknown')
		}

		/** @param {string[]} gates prerequisite checks the user or administrator must activate */
		function activationText(gates) {
			const labels = {
				eligibility: t('mcp', '“Can connect” is on'),
				connection: t('mcp', 'the personal connection is on'),
				app: t('mcp', 'the app is available'),
			}
			return t('mcp', 'Allowed when all apply: {conditions}', { conditions: gates.map((gate) => labels[gate]).join(', ') }, undefined, { escape: false })
		}

		/** What a path or calendar answer means, from its codes (AccessInspector, CalendarAccessExplainer).
		 * @param {object} answer resource explanation returned by the inspector
		 * @return {string}
		 */
		function explanation(answer) {
			const checks = { policy: t('mcp', 'the MCP policy'), native_acl: t('mcp', 'the Nextcloud permissions'), exclusion: t('mcp', 'the exclusion tags'), resource_scope_unknown: t('mcp', 'the resource scope'), grant_unknown: t('mcp', 'a group grant'), eligibility_unknown: t('mcp', 'a group eligibility') }
			const exclusions = {
				tag_direct: t('mcp', 'Not reached: it carries an exclusion tag.'),
				tag_folder: t('mcp', 'Not reached: it is inside the excluded folder {folder}.', { folder: answer.folder || '' }),
				tag_share_origin: t('mcp', 'Not reached: the shared item is excluded in the files of its owner.'),
				backup_of_excluded: t('mcp', 'Not reached: it is an MCP backup of an excluded file.'),
				invalid_configuration: t('mcp', 'Not reached: the saved exclusion tags cannot be read, so every file is refused.'),
			}
			switch (answer.reason) {
			case 'allowed': return t('mcp', 'Reached: every check passed.')
			case 'blocked': return t('mcp', 'Not reached: {reason}', { reason: context.gateText(answer.gate) })
			case 'out_of_scope': return t('mcp', 'Not reached: outside the resource scope of this user.')
			case 'not_found': return t('mcp', 'Not reached: the path does not exist in the files of this user.')
			case 'no_native_access': return t('mcp', 'Not reached: the user has no access to it in Nextcloud.')
			case 'read_only': return t('mcp', 'Not reached for this operation: the user can only read it in Nextcloud.')
			case 'excluded': return exclusions[answer.exclusion] || t('mcp', 'Not reached: it is excluded from MCP access.')
			case 'not_evaluated': return t('mcp', 'Not confirmed: {check} could not be checked, so access is not known.', { check: checks[answer.gate] || answer.gate })
			default: return answer.reason
			}
		}

		Object.assign(context, { moduleName, operationName, gateText, grantText, sourceText, resultText, explanation, activationText })
	}
})((globalThis.window || globalThis).OCA.Mcp.Admin)
