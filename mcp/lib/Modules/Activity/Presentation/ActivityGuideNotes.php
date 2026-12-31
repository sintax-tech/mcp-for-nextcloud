<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Activity\Presentation;

use OCA\Mcp\L10n\Translator;

/** Fixed privacy and continuation guidance, shared by the guide and tool description. */
final class ActivityGuideNotes {
	/** Static guide only. */
	private function __construct() {}
	/** @return list<string> conservative first-slice guidance */
	public static function notes(): array { return [
		ActivitySchema::NOTE,
		'When the administrator enables it, each write made through this server also appears in the Activity app of the user who asked for it, with the tool and the app. A result that is partial or not confirmed appears as incomplete. This list does not return those entries. The administrator may also record the writes of all users in the audit log of the server, kept only when the Auditing / Logging app is enabled and the server log accepts the Info level for it. No tool here reads the separate audit file. If the server sends its audit entries to the normal log, the log tools show them to whoever may use them.',
		Translator::t('An Activity entry can link to a single confirmed item while you still have access. The entry keeps the same description when access is lost.'),
		Translator::t('The audit log can include the type and ID of a confirmed item. It omits titles, paths and credentials.'),
	]; }
}
