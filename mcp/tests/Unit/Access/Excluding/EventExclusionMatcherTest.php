<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionMatcher};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;

/** A deny predicate alone, without a native ACL grant, organizer inference or participant materialization. */
final class EventExclusionMatcherTest extends TestCase {
	/** @return void Organizer and participant copies remain independent under personal exclusions. */
	public function testPersonalOrganizerAndParticipantRulesStayActorLocal(): void {
		$matcher = new EventExclusionMatcher();
		$organizer = [EventExclusionIdentity::personal('organizer', 'same-uid')];
		self::assertTrue($matcher->excludes($organizer, 'organizer', 'organizer', 'same-uid'));
		self::assertFalse($matcher->excludes($organizer, 'participant', 'participant', 'same-uid'));
		self::assertFalse($matcher->excludes($organizer, 'participant', 'organizer', 'same-uid'), 'shared owner is not the actor');
		$participant = [EventExclusionIdentity::personal('participant', 'same-uid')];
		self::assertTrue($matcher->excludes($participant, 'participant', 'participant', 'same-uid'));
		self::assertFalse($matcher->excludes($participant, 'organizer', 'organizer', 'same-uid'));
	}

	/** @return void An administrative scheduled UID protects copies even without organizer or participant metadata. */
	public function testGlobalAdministrativeUidReachesUnrelatedAndMetadataFreeCopies(): void {
		$rules = [EventExclusionIdentity::administrative('scheduled', 'same-uid', null)];
		$matcher = new EventExclusionMatcher();
		foreach (['organizer', 'participant', 'independent-origin'] as $owner) {
			self::assertTrue($matcher->excludes($rules, $owner, $owner, 'same-uid'));
		}
		self::assertFalse($matcher->excludes($rules, 'organizer', 'organizer', 'new-uid'));
	}

	/** @return void Moving with UID+owner preserved keeps the rule; an unrelated owner does not inherit a common rule. */
	public function testCommonAdministrativeRuleUsesTheNativeOwnerAndExactUid(): void {
		$rules = [EventExclusionIdentity::administrative('common', 'same-uid', 'owner')];
		$matcher = new EventExclusionMatcher();
		self::assertTrue($matcher->excludes($rules, 'sharee', 'owner', 'same-uid'));
		self::assertFalse($matcher->excludes($rules, 'owner', 'other-owner', 'same-uid'));
		self::assertFalse($matcher->excludes($rules, 'owner', 'owner', 'SAME-UID'));
	}

	/** @return void Removing a personal rule cannot erase a remaining administrative denial. */
	public function testRemovingOneLayerNeverMakesAnotherLayerPermissive(): void {
		$admin = EventExclusionIdentity::administrative('scheduled', 'same-uid', null);
		$personal = EventExclusionIdentity::personal('alice', 'same-uid');
		$matcher = new EventExclusionMatcher();
		self::assertTrue($matcher->excludes([$personal, $admin], 'alice', 'alice', 'same-uid'));
		self::assertTrue($matcher->excludes([$admin], 'alice', 'alice', 'same-uid'));
		self::assertTrue($matcher->excludes([$personal], 'alice', 'alice', 'same-uid'));
		self::assertFalse($matcher->excludes([], 'alice', 'alice', 'same-uid'));
	}

	/** @return void Even a matching first rule cannot hide a malformed tail of a policy read. */
	public function testMalformedRulesNeverProduceAnApparentlyValidPartialDecision(): void {
		$this->expectException(PolicyUnavailable::class);
		(new EventExclusionMatcher())->excludes([EventExclusionIdentity::personal('alice', 'same-uid'), null], 'alice', 'alice', 'same-uid');
	}
}
