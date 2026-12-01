<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Events;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceExclusionMatcher;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId;
use PHPUnit\Framework\TestCase;
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** Occurrence rules add RID matching to the event codec; they never widen its actor or administrative scope. */
final class OccurrenceExclusionMatcherTest extends TestCase {
	/** @return void excluding a personal occurrence never affects another participant or another original RID */
	public function testPersonalRuleIsOnlyTheActorsOriginalOccurrence(): void {
		$rid = OccurrenceRecurrenceId::date('20270315');
		$rule = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'meeting-uid'), $rid);
		$matcher = new OccurrenceExclusionMatcher();
		self::assertTrue($matcher->excludes([$rule], 'alice', 'owner', 'meeting-uid', $rid));
		self::assertFalse($matcher->excludes([$rule], 'bob', 'owner', 'meeting-uid', $rid));
		self::assertFalse($matcher->excludes([$rule], 'alice', 'owner', 'meeting-uid', OccurrenceRecurrenceId::date('20270316')));
		self::assertFalse($matcher->excludes([$rule], 'alice', 'owner', 'different-uid', $rid));
	}

	/** @return void a global administrative UID rule covers copied scheduling objects only at the same typed RID */
	public function testAdministrativeSchedulingUsesGlobalUidAndTypedRid(): void {
		$rid = OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-15T13:00:00Z'));
		$rule = new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('scheduled', 'meeting-uid', null), $rid);
		$equivalent = OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-15T09:00:00-04:00'));
		$matcher = new OccurrenceExclusionMatcher();
		self::assertTrue($matcher->excludes([$rule], 'bob', 'unrelated-origin', 'meeting-uid', $equivalent));
		self::assertFalse($matcher->excludes([$rule], 'bob', 'unrelated-origin', 'meeting-uid', OccurrenceRecurrenceId::date('20270315')));
	}

	/** @return void common events keep their owner's UID namespace, independent of the caller */
	public function testAdministrativeCommonEventKeepsOwnerNamespace(): void {
		$rid = OccurrenceRecurrenceId::date('20270315');
		$rule = new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('common', 'event-uid', 'alice'), $rid);
		$matcher = new OccurrenceExclusionMatcher();
		self::assertTrue($matcher->excludes([$rule], 'bob', 'alice', 'event-uid', $rid));
		self::assertFalse($matcher->excludes([$rule], 'bob', 'carol', 'event-uid', $rid));
	}

	/** @return void even a malformed tail after an early match must fail the whole policy closed */
	public function testCompleteRuleListIsValidatedBeforeMatching(): void {
		$rid = OccurrenceRecurrenceId::date('20270315');
		$rule = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'event-uid'), $rid);
		$this->expectException(PolicyUnavailable::class);
		(new OccurrenceExclusionMatcher())->excludes([$rule, new \stdClass()], 'alice', 'alice', 'event-uid', $rid);
	}

	/** @return void removing a personal rule does not remove the administrative denial */
	public function testAdministrativeRuleSurvivesPersonalRemoval(): void {
		$rid = OccurrenceRecurrenceId::date('20270315');
		$personal = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'event-uid'), $rid);
		$admin = new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('common', 'event-uid', 'alice'), $rid);
		$matcher = new OccurrenceExclusionMatcher();
		self::assertTrue($matcher->excludes([$personal, $admin], 'alice', 'alice', 'event-uid', $rid));
		self::assertTrue($matcher->excludes([$admin], 'alice', 'alice', 'event-uid', $rid));
	}
}
