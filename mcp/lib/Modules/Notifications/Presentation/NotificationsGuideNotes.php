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
	public static function notes(): array { return [NotificationsSchema::NOTE, NotificationsSchema::DISMISS, 'notifications_send sends a native notification only to the authenticated user, with the notifications.send grant. An optional link must belong to this instance. Preview before confirm:true; sent means read-back confirmed it, uncertain means delivery could not be confirmed, and not_sent means nothing was stored. Never repeat an uncertain send automatically.']; }
}
