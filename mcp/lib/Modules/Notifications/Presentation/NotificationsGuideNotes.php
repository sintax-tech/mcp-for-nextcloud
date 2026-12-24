<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Presentation;

/** Common fixed guidance for discovery and the guide. */
final class NotificationsGuideNotes {
	/** Static guide only. */
	private function __construct() {}

	/** @return list<string> privacy and coverage limits */
	public static function notes(): array {
		return [
			NotificationsSchema::NOTE,
			NotificationsSchema::DISMISS,
			'notifications_send sends a native notification only to the authenticated user, with the notifications.send grant. '
				. 'It requires an enabled Notifications app with a compatible native API. An optional link must belong to this instance. '
				. 'The authorized call sends immediately, without a preview and without confirm: an autonomous or scheduled agent '
				. 'can report to its user without an interactive reply. The sent receipt confirms storage in the notification list. '
				. 'Push delivery depends on the device and Nextcloud push settings. Dismissing the list entry later cannot recall '
				. 'what was already delivered. An uncertain receipt means storage could not be confirmed. The not_sent receipt means '
				. 'nothing was stored. Never repeat an uncertain send automatically.',
		];
	}
}
