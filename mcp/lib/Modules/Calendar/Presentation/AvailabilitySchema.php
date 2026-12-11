<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\Mcp\Tools\ToolDefinition;

/** The bounded single-window availability input, separate from event creation. */
final class AvailabilitySchema {
	/** Tool selection for availability questions in discovery and the Calendar guide. */
	public const ROUTING_NOTE = 'For questions about free time or availability, such as "What time am I free tomorrow?", "When can I meet?" or "Suggest a time", use '
		. 'calendar_suggest_times to find free slots over a period and calendar_check_availability to check one exact window. '
		. 'This applies to the authenticated user and to other people. Use calendar_list_events only to see which events are on the calendar.';

	/** Availability guidance for event listing, which can be visible without the availability tools. */
	public const LISTING_NOTE = 'When calendar_suggest_times or calendar_check_availability is available, use them to find free time; '
		. 'calendar_list_events lists events and does not determine free time. Without them, gaps between listed events are not confirmed free time: '
		. 'say so and suggest that an administrator can grant Calendar availability.';

	/** Guide and tool description are fixed English text, as for the existing tool catalog. */
	public const NOTE = 'Checks one 15–240 minute window for up to 20 exact local account IDs, with an explicit IANA timezone and ISO timestamps with offsets. Use this to check a specific proposed slot. For availability across a day or period, call calendar_suggest_times once with the entire requested horizon and working interval, without splitting the request into separate checks. Other participants return only native free, busy or unknown. The authenticated user is included only when their account ID is listed in participants. '
		. self::PERSONAL_NOTE
		. ' External, ambiguous, missing or uncheckable participants are unknown, never free. Collection-restricted Calendar access is refused because the native free/busy API cannot preserve that restriction. The explicit window has no search horizon. No reservation, invitation or other write is made.';

	/** Shared description of the optional actor-only projection. */
	public const PERSONAL_NOTE = 'With Calendar read access, readable, active, non-transparent events are busy for the authenticated user when they organize or attend without declining, or when the event has no participants and is on one of their own, non-subscribed calendars. Other readable, active, non-transparent events are informational. Native busy time without a personally classified event remains busy. Informational does not mean free in Nextcloud. When native_busy_conflicts lists a time, tell the user that Nextcloud shows them as busy to people who invite them before scheduling a meeting at that time.';

	/** Static definitions only. */
	private function __construct() {}

	/** @return ToolDefinition read operation with the separate, default-denied availability grant */
	public static function definition(): ToolDefinition {
		return CalendarSchema::definition('calendar_check_availability', 'read', self::ROUTING_NOTE . ' ' . self::NOTE, [
			'participants' => self::participants(),
			'start' => CalendarSchema::date('Inclusive ISO timestamp with Z or an explicit offset.'),
			'end' => CalendarSchema::date('Exclusive ISO timestamp with Z or an explicit offset, 15–240 minutes after start.'),
			'timezone' => CalendarSchema::text('Explicit IANA timezone used to display the window; offsets define the instants, including daylight-saving overlaps.', 1, 64),
		], ['participants', 'start', 'end', 'timezone'], grantAnyOf: ['availability'], ui: AvailabilityView::ui());
	}

	/** @return array<string, mixed> exact bounded account IDs shared by both availability reads */
	public static function participants(): array {
		return [
			'type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'uniqueItems' => true,
			'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
			'description' => 'Exact local account IDs, not display names. External addresses or unknown IDs remain unknown; no account search is performed.',
		];
	}
}
