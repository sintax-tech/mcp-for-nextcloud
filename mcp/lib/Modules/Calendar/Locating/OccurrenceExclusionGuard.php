<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Locating;

use Closure;
use DateTimeZone;
use OCA\Mcp\Access\Excluding\Events\EventRuleSnapshot;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use Sabre\VObject\Component\VEvent;
use Throwable;

/** Deny-only admission of a native occurrence using the caller's complete operation-local policy snapshot. */
final class OccurrenceExclusionGuard {
	/** @param OccurrenceRecurrenceIdReader $ids Native original typed RID reader, without source mutation. */
	public function __construct(private OccurrenceRecurrenceIdReader $ids) {}

	/** Native ACL, classification, grants and collection scope remain the caller's responsibility.
	 * @param EventRuleSnapshot $policy Complete snapshot already loaded once for this operation, never an empty fallback.
	 * @param string $actorId Authenticated operation actor.
	 * @param string $ownerId Current native calendar owner, independent of actor.
	 * @param VEvent $event Fresh native component, including the original RID of a moved override.
	 * @param DateTimeZone $timezone Native calendar zone for floating values.
	 * @return void
	 * @throws CalendarException Generic not-found denial without policy identity, RID or native content.
	 * @throws PolicyUnavailable When identity or policy evaluation cannot be determined safely.
	 */
	public function assertAllowed(EventRuleSnapshot $policy, string $actorId, string $ownerId, VEvent $event, DateTimeZone $timezone): void {
		try {
			$uid = (string)($event->UID ?? '');
			if ($policy->excludesSeries($actorId, $ownerId, $uid)
				|| $policy->excludesOccurrence($actorId, $ownerId, $uid, $this->ids->fromEvent($event, $timezone))) {
				throw CalendarException::notFound();
			}
		} catch (CalendarException $error) { throw $error; }
		catch (Throwable) { throw new PolicyUnavailable('Occurrence exclusion policy unavailable'); }
	}

	/** Must finish before the split caller projects counts or performs its first PUT.
	 * @param EventRuleSnapshot $policy Complete snapshot of the original series, never the new UID.
	 * @param string $actorId Authenticated operation actor.
	 * @param string $ownerId Current native owner of the original series.
	 * @param string $uid Original exact UID, before any fork identity is generated.
	 * @param Closure $wouldMigrate Native-only proof Closure(OccurrenceRecurrenceId):?bool; false proves the occurrence stays untouched,
	 * true means migration, null means unknown. No client assertions, effects or window-based assumptions are allowed.
	 * @return void
	 * @throws CalendarException Generic denial for series protection or any applicable RID not proven untouched.
	 * @throws PolicyUnavailable When the original operation identity or complete policy cannot be evaluated safely.
	 */
	public function assertSplitAllowed(EventRuleSnapshot $policy, string $actorId, string $ownerId, string $uid, Closure $wouldMigrate): void {
		if ($policy->excludesSeries($actorId, $ownerId, $uid)) throw CalendarException::notFound();
		foreach ($policy->applicableOccurrenceIds($actorId, $ownerId, $uid) as $rid) {
			try {
				$migrates = $wouldMigrate($rid);
			} catch (Throwable) {
				// Native proof errors can contain private recurrence data; never expose their chain or count.
				throw CalendarException::notFound();
			}
			if ($migrates !== false) throw CalendarException::notFound();
		}
	}

}
