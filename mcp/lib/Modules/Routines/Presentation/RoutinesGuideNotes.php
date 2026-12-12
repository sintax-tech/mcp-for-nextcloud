<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Routines\Presentation;

use OCA\Mcp\Mcp\Guide\ToolGuideNote;

/** Fixed routine guidance, shared by the guide and the tool descriptions. */
final class RoutinesGuideNotes {
	/** Static guide only. */
	private function __construct() {
	}

	/** @return list<ToolGuideNote> guidance of the meeting, mail card, dossier and My Day routines */
	public static function notes(): array {
		return [
			new ToolGuideNote(['routines_create_meeting'], RoutinesSchema::MEETING_NOTE),
			new ToolGuideNote(['routines_create_mail_card'], MailCardSchema::NOTE),
			new ToolGuideNote(['routines_prepare_meeting'], RoutinesSchema::PREPARE_NOTE),
			new ToolGuideNote([MyDaySchema::TOOL], MyDaySchema::NOTE),
		];
	}
}
