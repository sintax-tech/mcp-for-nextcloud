<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

use OCA\Mcp\L10n\Translator;

/** Published synchronization behavior and argument errors. */
final class MailSyncMessages {
	public const TOOL = 'Refresh the Mail cache from the server. Use mailbox with mailbox_id for one folder, folders with account_id for the folder tree, or account with account_id for its admitted folders. Requires mail.read. Each target has a 60-second cooldown shared with sync_before.';

	/** @return string Invalid target combination. */
	public static function scope(): string {
		return Translator::t('Use mailbox with mailbox_id, or folders or account with account_id.');
	}

	/** @return string Contradictory refresh arguments. */
	public static function aliases(): string {
		return Translator::t('sync_before and live must agree when both are supplied.');
	}

	/** @return array<string,array<string,mixed>> Optional arguments for cached reads. */
	public static function properties(): array {
		return ['sync_before' => MailSchema::boolean('Refresh the requested Mail cache before reading, subject to its cooldown.'),
			'live' => MailSchema::boolean('Alias for sync_before.')];
	}
}
