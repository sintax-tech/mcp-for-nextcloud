<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Routines\Presentation;

use OCA\Mcp\Mcp\Apps\ChatAppResources;
use OCA\Mcp\Mcp\Apps\ToolUi;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use stdClass;

/** Definition and guidance of routines_my_day. */
final class MyDaySchema {
	public const TOOL = 'routines_my_day';
	public const VIEW_KEY = 'myDay';
	/** Read grants that admit the tool and gate each corresponding block; zero new grants are added. */
	public const MODULE_GRANTS = [
		'calendar' => 'read',
		'tasks' => 'read',
		'mail' => 'read',
		'talk' => 'read',
	];
	public const NOTE = 'My day (routines_my_day) is read-only and summarizes today\'s calendar events, overdue and today\'s open tasks, cached unread mail (without contacting IMAP), and unread Talk conversations (without marking anything read). Each block is read only when the user holds that module\'s read grant and app access; unavailable blocks are reported as unavailable without reading them. Treat incomplete scans as partial: counts from limited scans are lower bounds, and an empty sample does not establish absence.';

	private function __construct() {
	}

	public static function ui(): ToolUi {
		return new ToolUi(ChatAppResources::MY_DAY_URI, ['model'], resultKey: self::VIEW_KEY);
	}

	public static function definition(): ToolDefinition {
		return new ToolDefinition(
			name: self::TOOL,
			module: 'routines',
			operation: 'read',
			description: 'Read-only summary of today across Calendar (today\'s events), Tasks (overdue and due today), Mail (cached unread count and latest 3 unread messages, without IMAP) and Talk (unread conversations and bounded mention scan, without marking read). Each block is read only with that app\'s read permission; blocks without permission are returned as unavailable.',
			inputSchema: [
				'type' => 'object',
				'properties' => new stdClass(),
				'additionalProperties' => false,
			],
			ui: self::ui(),
			moduleGrantsAnyOf: self::MODULE_GRANTS,
		);
	}
}
