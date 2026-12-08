<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use OCA\Mcp\Modules\Calendar\Approval\{CalendarDraft, PreparedCalendarWrite, SeriesSplitContext, SharedGuard};
use OCA\Mcp\Modules\Calendar\Composing\{EventUid, SeriesPartition, SplitIdentities};
use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use OCA\Mcp\Modules\Calendar\Locating\{EventRepository, OccurrenceId, ScopedCalendarAccess, SplitExclusionGate, StoredEvent};
use OCA\Mcp\Modules\Calendar\Presentation\SeriesSplitMessages;
use OCA\Mcp\Modules\Calendar\Scheduling\InvitationForecast;
use OCA\Mcp\Modules\Calendar\Writing\{RecurrenceCapacity, SeriesSplitWrite};
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Prepares "this and the following" of calendar_update_event: the old series truncated before the cut and a new series
 * from it, with both native admissions and both invitation forecasts, and nothing written. Every check runs again on
 * each preparation, so a confirmed call is decided on the state it finds. Dispatch delegates the two single-attempt
 * native writes and their observed receipts to SeriesSplitWrite; preview never dispatches it.
 */
final class SeriesSplitDraft implements CalendarDraft {
	/**
	 * @param ScopedCalendarAccess $access Native ACL and resource-scope admission.
	 * @param SharedGuard $shared Shared-calendar confirmation.
	 * @param EventRepository $events Full-object classification, ETag admission and free UID check.
	 * @param SeriesSplitPolicy $policy Grants, selector and organizer authority.
	 * @param SplitExclusionGate $exclusions Protected occurrences, checked before any projection.
	 * @param SeriesPartition $partition The two documents.
	 * @param SeriesSplitChange $changes Requested fields, on the new series only.
	 * @param SplitIdentities $identities Exceptions the new series would lose.
	 * @param RecurrenceCapacity $capacity Native read-only index and invitation admission of each document.
	 * @param SplitIndexCoverage $coverage Native index range of each document, holding every occurrence.
	 * @param InvitationForecast $forecast Native invitation messages of each document.
	 * @param ITimeFactory $time Change-stamp clock.
	 * @param SeriesSplitWrite $writes Two conditional native writes, each followed by an independent readback.
	 */
	public function __construct(private ScopedCalendarAccess $access, private SharedGuard $shared, private EventRepository $events,
		private SeriesSplitPolicy $policy, private SplitExclusionGate $exclusions, private SeriesPartition $partition,
		private SeriesSplitChange $changes, private SplitIdentities $identities, private RecurrenceCapacity $capacity,
		private SplitIndexCoverage $coverage, private InvitationForecast $forecast, private ITimeFactory $time, private SeriesSplitWrite $writes) {}

	/** @param array<string, mixed> $arguments Update arguments with splitFrom. @param string $userId Authenticated actor. @return array<string, mixed> Shared-calendar refusal or the measured two-stage effect receipt. */
	public function execute(array $arguments, string $userId): array {
		$prepared = $this->prepare($arguments, $userId);
		return is_array($prepared) ? $prepared : $prepared->dispatch();
	}

	/**
	 * @param array<string, mixed> $arguments Update arguments with splitFrom.
	 * @param string $userId Authenticated actor.
	 * @return PreparedCalendarWrite|array<string, mixed> Both documents and their forecasts, or the existing shared-calendar refusal.
	 * @throws CalendarArgumentException On a selector combined with another branch or of the wrong form; grants precede it.
	 * @throws CalendarException On grant, ACL, classification, ETag, authority, exclusion, cut, lost identity or native admission refusal.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable When the grants or the exclusions cannot be read.
	 */
	public function prepare(array $arguments, string $userId): PreparedCalendarWrite|array {
		$this->policy->requireGrants($userId);
		$selector = $this->policy->selector($arguments);
		$calendar = $this->access->resolveWritable($userId, $arguments['calendar']);
		if (($refusal = $this->shared->confirm($calendar, $userId, $arguments)) !== null) { return $refusal; }
		// Before the object is read: a hidden series gets the generic refusal, never an ETag, type, zone or role answer.
		$policy = $this->events->policySnapshot();
		$this->exclusions->assertSplitAllowed($policy, $userId, $calendar->ownerId, (string)$arguments['uid']);
		$stored = $this->events->forChange($calendar, $arguments['uid'], $userId, $arguments['etag'] ?? null, null, $policy);
		$before = new StoredEvent($stored->id, $stored->uri, $stored->etag, clone $stored->vcalendar, $stored->policy);
		$master = $before->master();
		if ($master === null || !$before->recurring()) { throw CalendarException::blocked(SeriesSplitMessages::notOccurrence()); }
		$cut = OccurrenceId::parse($selector, $master, $before->vcalendar, 'splitFrom');
		$this->policy->requireRole($before, $userId);
		$uid = EventUid::random();
		$split = $this->partition->split($before->vcalendar, $cut, $uid, $this->time->now());
		$migrated = clone $split->new;
		$externalGuests = $this->changes->apply($arguments, $userId, $split->new);
		if (($affected = $this->identities->affected($split->new, $uid) + $this->identities->lost($migrated, $split->new, $uid)) > 0) {
			throw CalendarException::conflict(SeriesSplitMessages::affected($affected));
		}
		// The requested changes may move the end away from a PERIOD the partition kept at the new start.
		$this->identities->assertStartPeriod($split->new, $uid);
		$uri = $uid . '.ics';
		$this->events->assertFree($calendar, $uid, $uri);
		$principals = array_values(array_unique([$calendar->ownerPrincipal, 'principals/users/' . $userId]));
		$notify = ($arguments['send_invitations'] ?? false) === true;
		[$old, $new, $current] = [$split->old->serialize(), $split->new->serialize(), $before->vcalendar->serialize()];
		$this->capacity->assertWritable($userId, $new, null, $principals, $notify);
		$this->capacity->assertWritable($userId, $old, $current, $principals, $notify);
		$this->coverage->assertCovered($split->new);
		$this->coverage->assertCovered($split->old);
		$context = new SeriesSplitContext($cut, $split->new, $uid, $uri,
			$this->identities->counts($split->new, $uid, $migrated),
			$this->forecast->messages($userId, $principals, $new, null), $this->forecast->messages($userId, $principals, $old, $current), $principals, $notify, $migrated);
		return new PreparedCalendarWrite($calendar, null, $before, $split->old,
			fn (): array => $this->writes->write($calendar, $before, $split->old, $context, $arguments, $userId), null, $context, $externalGuests);
	}
}
