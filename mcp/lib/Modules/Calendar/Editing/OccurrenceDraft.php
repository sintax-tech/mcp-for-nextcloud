<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use OCA\Mcp\Modules\Calendar\Approval\{CalendarDraft, OccurrenceWriteContext, PreparedCalendarWrite, SharedGuard};
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Locating\{EventRepository, OccurrenceLocator, ScopedCalendarAccess, StoredEvent};
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Modules\Calendar\Writing\OccurrenceReceipt;
use OCP\AppFramework\Utility\ITimeFactory;

/** Prepares the isolated-occurrence branch of the existing update tool; preparation alone never dispatches DAV. */
final class OccurrenceDraft implements CalendarDraft {
	/**
	 * @param ScopedCalendarAccess $access Existing native ACL and resource-scope admission.
	 * @param SharedGuard $shared Existing shared-calendar confirmation.
	 * @param EventRepository $events Full-object classification and ETag admission.
	 * @param OccurrenceLocator $locator Native original-identity selection.
	 * @param OccurrencePolicy $policy Additional grants and organizer authority.
	 * @param OccurrenceEdit $editor Selected component mutation only.
	 * @param OccurrenceReceipt $receipt Single conditional PUT followed by readback.
	 * @param ITimeFactory $time Change-stamp clock.
	 * @param \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity $capacity Native read-only index and significant reply admission.
	 */
	public function __construct(private ScopedCalendarAccess $access, private SharedGuard $shared, private EventRepository $events,
		private OccurrenceLocator $locator, private OccurrencePolicy $policy, private OccurrenceEdit $editor,
		private OccurrenceReceipt $receipt, private ITimeFactory $time, private \OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity $capacity) {}

	/** @param array<string, mixed> $arguments Admitted selftest input. @param string $userId Authenticated actor. @return array<string, mixed> Single dispatch or existing shared-calendar refusal. */
	public function execute(array $arguments, string $userId): array {
		$prepared = $this->prepare($arguments, $userId);
		return is_array($prepared) ? $prepared : $prepared->dispatch();
	}

	/**
	 * @param array<string, mixed> $arguments Existing update arguments plus recurrenceId.
	 * @param string $userId Authenticated actor.
	 * @return PreparedCalendarWrite|array<string, mixed> Request-local proposal or the existing shared-calendar refusal.
	 * @throws CalendarArgumentException On a missing or invalid selector; grants precede this validation.
	 * @throws \OCA\Mcp\Modules\Calendar\Failures\CalendarException On grant, ACL, classification, identity, role or ETag refusal.
	 */
	public function prepare(array $arguments, string $userId): PreparedCalendarWrite|array {
		$this->policy->requireGrants($userId);
		if (!array_key_exists('recurrenceId', $arguments)) {
			$message = \OCA\Mcp\Modules\Calendar\Presentation\OccurrenceMessages::missingSelector();
			throw new CalendarArgumentException($message, 'recurrenceId', $message);
		}
		if (!is_string($arguments['recurrenceId'])) {
			throw new CalendarArgumentException(CalendarMessages::invalidIsoDate('recurrenceId'), 'recurrenceId');
		}
		$calendar = $this->access->resolveWritable($userId, $arguments['calendar']);
		if (($refusal = $this->shared->confirm($calendar, $userId, $arguments)) !== null) { return $refusal; }
		[$stored, $selected] = $this->events->forOccurrenceChange($calendar, $arguments['uid'], $userId, $arguments['etag'] ?? null,
			fn (StoredEvent $event) => $this->locator->find($event, $arguments['recurrenceId']));
		$before = new StoredEvent($stored->id, $stored->uri, $stored->etag, clone $stored->vcalendar, $stored->policy);
		$this->policy->requireRole($before, $selected, $userId, $arguments);
		$previous = clone $selected->event;
		['participation' => $participation, 'externalGuests' => $externalGuests] = $this->editor->apply($stored, $selected, $arguments, $userId, $this->time->now());
		$this->capacity->assertWritable($userId, $stored->vcalendar->serialize(), $before->vcalendar->serialize(),
			array_values(array_unique([$calendar->ownerPrincipal, 'principals/users/' . $userId])), ($arguments['send_invitations'] ?? false) === true);
		$context = new OccurrenceWriteContext($selected->id, $previous, clone $selected->event, $participation);
		return new PreparedCalendarWrite($calendar, null, $before, $stored->vcalendar,
			fn (): array => $this->receipt->update($calendar, $stored, $before, $context, $arguments, $userId), $context, externalGuests: $externalGuests);
	}
}
