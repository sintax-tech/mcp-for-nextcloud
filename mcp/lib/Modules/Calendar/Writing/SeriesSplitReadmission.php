<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Writing;

use OCA\Mcp\Modules\Calendar\Approval\{SeriesSplitContext, SharedGuard};
use OCA\Mcp\Modules\Calendar\Editing\{SeriesSplitPolicy, SplitIndexCoverage};
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{EventRepository, ScopedCalendarAccess, SplitExclusionGate, StoredEvent};
use OCA\Mcp\Platform\Dav\{Calendar, PrincipalPin, Session};
use Sabre\VObject\Component\VCalendar;

/** Rechecks current authority on the original object without rebuilding a partition, UID or invitation forecast. */
final class SeriesSplitReadmission {
	/** @param Session $session Native authenticated actor. @param ScopedCalendarAccess $access Current native ACL and scope. @param SharedGuard $shared Existing shared-calendar acknowledgment. @param EventRepository $events Classification and original ETag. @param SeriesSplitPolicy $policy Cumulative grants, organizer and original-identity proof. @param SplitExclusionGate $exclusions Fail-closed protection of the original UID. @param RecurrenceCapacity $capacity Read-only native admission of the already prepared old document. @param SplitIndexCoverage $coverage Running native index range of the prepared old document. */
	public function __construct(private Session $session, private ScopedCalendarAccess $access, private SharedGuard $shared,
		private EventRepository $events, private SeriesSplitPolicy $policy, private SplitExclusionGate $exclusions, private RecurrenceCapacity $capacity, private SplitIndexCoverage $coverage) {}

	/** @param string $actor Explicit confirmed actor. @return void Session absence or mismatch never becomes a write. @throws CalendarException On an unauthenticated or changed session, without either account's identity. */
	public function assertActor(string $actor): void {
		try { (new PrincipalPin($this->session))->assertActor($actor); }
		catch (\RuntimeException) { throw CalendarException::forbidden(); }
	}

	/** @param Calendar $source Original admitted collection. @param string $actor Explicit confirmed actor. @param StoredEvent|null $original Original object when a failed readmission requires a fresh disclosure decision. @param SeriesSplitContext|null $split Confirmed cut for the original exclusion check. @return Calendar Current in-scope collection with the same native identity and owner. @throws \Throwable On unreadable policy, hidden collection or object, changed identity or session. */
	public function visible(Calendar $source, string $actor, ?StoredEvent $original = null, ?SeriesSplitContext $split = null): Calendar {
		$this->assertActor($actor);
		$this->policy->requireGrants($actor);
		$current = $this->access->resolve($actor, $source->path);
		$this->sameCollection($source, $current);
		if ($original !== null && $split !== null) {
			$uid = (string)$original->master()?->UID;
			$policy = $this->events->policySnapshot();
			$this->exclusions->assertSplitAllowed($policy, $actor, $current->ownerId, $uid, $this->policy->wouldMigrate($split->cut->value()));
			// A stale ETag, organizer change or native capacity refusal is not a loss of visibility.
			// Recheck classification without the old ETag and without repeating role or write admission.
			$this->events->forDisclosure($current, $uid, $actor, $policy);
			// The original may have been deleted by another client. The surviving new object must
			// still be FULL and at the confirmed URI before its reference and forecasts are disclosed.
			$new = $this->events->forChange($current, $split->uid, $actor, null, null, $policy);
			if ($new->uri !== $split->uri) { throw CalendarException::notFound(); }
		}
		return $current;
	}

	/** @param Calendar $source Original collection. @param StoredEvent $before Complete original object with the unchanged ETag. @param VCalendar $truncated Already prepared old document. @param SeriesSplitContext $split Original cut and confirmed scheduling opt-in. @param array<string, mixed> $arguments Confirmed shared-calendar acknowledgment. @param string $actor Explicit actor. @return void Revalidates only the authority needed for the second PUT. @throws \Throwable On any changed or unavailable admission; the writer must report the surviving first effect. */
	public function check(Calendar $source, StoredEvent $before, VCalendar $truncated, SeriesSplitContext $split, array $arguments, string $actor): void {
		$this->assertActor($actor);
		$this->policy->requireGrants($actor);
		$selector = $this->policy->selector($arguments);
		$proof = $this->policy->wouldMigrate($selector);
		$current = $this->access->resolveWritable($actor, $source->path);
		$this->sameCollection($source, $current);
		if ($this->shared->confirm($current, $actor, $arguments) !== null) { throw CalendarException::forbidden(); }
		$uid = (string)$before->master()?->UID;
		// This is a new operation after the first PUT, never the snapshot retained by prepare().
		$policy = $this->events->policySnapshot();
		$this->exclusions->assertSplitAllowed($policy, $actor, $current->ownerId, $uid, $proof);
		$stored = $this->events->forSplit($current, $uid, $actor, $before->etag, $policy);
		$this->policy->requireRole($stored, $actor);
		$this->capacity->assertWritable($actor, $truncated->serialize(), $before->vcalendar->serialize(),
			array_values(array_unique([$current->ownerPrincipal, 'principals/users/' . $actor])), $split->notify);
		$this->coverage->assertCovered($truncated);
	}

	/** @param Calendar $before Prepared native identity. @param Calendar $current Current scoped identity. @return void Never redirect a prepared split to a replacement, subscription or new owner. @throws CalendarException The same refusal as a hidden resource. */
	private function sameCollection(Calendar $before, Calendar $current): void {
		if ($current->subscription || $current->id !== $before->id || $current->ownerId !== $before->ownerId
			|| $current->ownerPrincipal !== $before->ownerPrincipal || $current->uri !== $before->uri || $current->path !== $before->path) {
			throw CalendarException::notFound();
		}
	}
}
