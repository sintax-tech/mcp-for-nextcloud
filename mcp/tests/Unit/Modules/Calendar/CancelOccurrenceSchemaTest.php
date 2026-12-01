<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\CalendarToolCatalog;
use OCA\Mcp\Modules\Calendar\Tools\{CancelOccurrence, DeleteEvent};
use PHPUnit\Framework\TestCase;

/** A new cancellation flow is appended without changing the published whole-object deletion API. */
final class CancelOccurrenceSchemaTest extends TestCase {
	/** @return void Mandatory original identity is independently granted; existing snake/camel argument names stay published as approved. */
	public function testCancellationHasItsOwnWriteDefinition(): void {
		$definition = CancelOccurrence::definition()->toArray();
		self::assertSame('calendar_cancel_occurrence', $definition['name']);
		self::assertSame('calendar', $definition['module']);
		self::assertSame('delete', $definition['operation']);
		self::assertSame('occurrence.delete', $definition['argumentGrants']['recurrenceId']);
		$schema = $definition['inputSchema'];
		$properties = (array)$schema['properties'];
		self::assertFalse($schema['additionalProperties']);
		self::assertSame(['calendar', 'uid', 'recurrenceId'], $schema['required']);
		self::assertSame(['calendar', 'uid', 'recurrenceId', 'etag', 'send_invitations', 'confirm_shared'], array_keys($properties));
		self::assertSame('string', $properties['recurrenceId']['type']);
		self::assertStringContainsString('original start', strtolower($properties['recurrenceId']['description']));
		self::assertStringContainsString('never deletes the whole object', strtolower($definition['description']));
	}

	/** @return void Existing catalog entries retain their order and the existing delete definition still has no occurrence selector. */
	public function testExistingDeletionStaysWholeObjectAndNewToolIsLast(): void {
		$tools = CalendarToolCatalog::TOOLS;
		self::assertSame(CancelOccurrence::class, $tools[array_key_last($tools)]);
		self::assertSame(['calendar_list_calendars', 'calendar_list_events', 'calendar_create_event', 'calendar_update_event',
			'calendar_move_event', 'calendar_delete_event', 'calendar_transfer_event', 'calendar_check_availability', 'calendar_suggest_times'],
			array_map(static fn (string $tool): string => $tool::definition()->name, array_slice($tools, 0, -1)));
		$delete = DeleteEvent::definition()->toArray();
		self::assertSame('calendar_delete_event', $delete['name']);
		self::assertSame(['calendar', 'uid'], $delete['inputSchema']['required']);
		self::assertArrayNotHasKey('recurrenceId', (array)$delete['inputSchema']['properties']);
		self::assertSame('delete', $delete['operation']);
	}
}
