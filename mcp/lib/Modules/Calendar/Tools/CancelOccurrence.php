<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Tools;

use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Calendar\Deletion\{CancelOccurrenceHandler, CancelOccurrencePreview};
use OCA\Mcp\Modules\Calendar\Presentation\{CalendarMessages, CalendarSchema, CancelOccurrenceMessages};

/** Cancels one recurring occurrence through a native conditional update; never deletes the series object. */
final class CancelOccurrence implements WriteTool {
	/** @param CancelOccurrenceHandler $changes Confirmed effect. @param CancelOccurrencePreview $plans No-effect proposal. */
	public function __construct(private CancelOccurrenceHandler $changes, private CancelOccurrencePreview $plans) {}

	/** @return ToolDefinition New cancellation tool, appended after all published Calendar tools. */
	public static function definition(): ToolDefinition {
		return CalendarSchema::write('calendar_cancel_occurrence', 'delete', CancelOccurrenceMessages::TOOL
			. CalendarMessages::SEND_INVITATIONS_NOTE . CalendarMessages::SHARED_CONFIRMATION_SUFFIX, [
				'calendar' => CalendarSchema::calendar(), 'uid' => CalendarSchema::uid(),
				'recurrenceId' => CalendarSchema::text(CancelOccurrenceMessages::SELECTOR, 1, 64),
				'etag' => CalendarSchema::etag(), 'send_invitations' => CalendarSchema::sendInvitations(),
			], ['calendar', 'uid', 'recurrenceId'], true, ['recurrenceId' => 'occurrence.delete']);
	}

	/** @param array<string, mixed> $arguments Confirmed validated input. @param ToolContext $context Authenticated request context. @return array<string, mixed> Observed result or declared uncertainty. */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->changes->handle($context->userId, $arguments);
	}

	/** @param array<string, mixed> $arguments Unconfirmed validated input. @param ToolContext $context Authenticated request context. @return array<string, mixed> No-effect review. */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->plan($context->userId, $arguments);
	}
}
