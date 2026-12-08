<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Deletion;

use OCA\Mcp\Modules\Calendar\Approval\{CalendarDraft, OccurrenceWriteContext, PreparedCalendarWrite, SharedGuard};
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Locating\{EventRepository, ScopedCalendarAccess, StoredEvent};
use OCA\Mcp\Modules\Calendar\Presentation\{CalendarMessages, CancelOccurrenceMessages};
use OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity;
use OCP\AppFramework\Utility\ITimeFactory;

/** Revalidates cancellation authority and native capacity before both review and one conditional write. */
final class CancelOccurrenceDraft implements CalendarDraft {
	/** @param ScopedCalendarAccess $access Native collection ACL and narrowed scope. @param SharedGuard $shared Shared-calendar acknowledgment. @param EventRepository $events Classification and ETag admission. @param CancellationSelector $selector Bounded native original-instance identity. @param OccurrenceCancellationPolicy $policy Three independent grants and organizer authority. @param OccurrenceCancellation $changes One-instance proposal without DAV effects. @param CancellationReceipt $receipts Single PUT and readback. @param ITimeFactory $time Change clock. @param RecurrenceCapacity $capacity Native index and significant invitation preflight. */
	public function __construct(private ScopedCalendarAccess $access, private SharedGuard $shared, private EventRepository $events,
		private CancellationSelector $selector, private OccurrenceCancellationPolicy $policy, private OccurrenceCancellation $changes,
		private CancellationReceipt $receipts, private ITimeFactory $time, private RecurrenceCapacity $capacity) {}

	/** @param array<string, mixed> $arguments Admitted cancellation arguments. @param string $userId Authenticated actor. @return array<string, mixed> Single dispatch or existing shared-calendar refusal. */
	public function execute(array $arguments, string $userId): array {
		$prepared = $this->prepare($arguments, $userId);
		return is_array($prepared) ? $prepared : $prepared->dispatch();
	}

	/** @param array<string, mixed> $arguments Validated cancellation input. @param string $userId Explicit authenticated actor. @return PreparedCalendarWrite|array<string, mixed> Request-local proposal, never dispatched during preparation. @throws CalendarArgumentException Missing or malformed selector after grants. @throws \OCA\Mcp\Modules\Calendar\Failures\CalendarException Grant, scope, ACL, identity, role, last-instance or ETag refusal. */
	public function prepare(array $arguments, string $userId): PreparedCalendarWrite|array {
		$this->policy->requireGrants($userId);
		if (!array_key_exists('recurrenceId', $arguments)) {
			$message = CancelOccurrenceMessages::missingSelector(); throw new CalendarArgumentException($message, 'recurrenceId', $message);
		}
		if (!is_string($arguments['recurrenceId'])) { throw new CalendarArgumentException(CalendarMessages::invalidIsoDate('recurrenceId'), 'recurrenceId'); }
		$calendar = $this->access->resolveWritable($userId, $arguments['calendar']);
		if (($refusal = $this->shared->confirm($calendar, $userId, $arguments)) !== null) { return $refusal; }
		[$stored, $selected] = $this->events->forOccurrenceChange($calendar, $arguments['uid'], $userId, $arguments['etag'] ?? null,
			fn (StoredEvent $event) => $this->selector->find($event, $arguments['recurrenceId']));
		$before = new StoredEvent($stored->id, $stored->uri, $stored->etag, clone $stored->vcalendar, $stored->policy);
		$this->policy->requireRole($before, $selected, $userId);
		$previous = clone $selected->event;
		$mode = $this->changes->apply($stored, $selected, $this->time->now());
		if ($mode !== 'already-cancelled') {
			$this->capacity->assertWritable($userId, $stored->vcalendar->serialize(), $before->vcalendar->serialize(),
				array_values(array_unique([$calendar->ownerPrincipal, 'principals/users/' . $userId])), ($arguments['send_invitations'] ?? false) === true);
		}
		$after = clone $selected->event; $after->STATUS = 'CANCELLED';
		$context = new OccurrenceWriteContext($selected->id, $previous, $after, null, ['mode' => $mode, 'existing' => $selected->existing]);
		return new PreparedCalendarWrite($calendar, null, $before, $stored->vcalendar,
			fn (): array => $this->receipts->write($calendar, $stored, $before, $context, $arguments, $userId), $context);
	}
}
