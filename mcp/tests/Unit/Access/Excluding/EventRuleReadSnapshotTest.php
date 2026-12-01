<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{CalendarEventProtectionProvider, EventExclusionIdentity, EventExclusionRule, EventRuleConfig, EventRuleNativeContext, EventRuleReadSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId, PersonalEventPointer, PersonalEventQuery, PersonalEventSelection, PersonalOccurrenceSelection};
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;

/** Local projection consumes complete config and prepared native facts under the facade's one existing mutex. */
final class EventRuleReadSnapshotTest extends TestCase {
	/** @return void Admin entries stay opaque, own marks have pointers but no protection boolean, and shared owner drives status. */
	public function testOpaqueEntriesOwnMarksAndOwnerAwareStatusUseOneRevision(): void {
		$f = new EventRuleFixture($this);
		$personal = EventExclusionIdentity::personal('alice', 'uid');
		$pointer = new PersonalEventPointer('shared', 'event.ics');
		$f->seed($f->document->encode([
			new EventExclusionRule(str_repeat('a', 32), $personal, 1, $pointer),
			new EventExclusionRule(str_repeat('b', 32), EventExclusionIdentity::personal('bob', 'uid'), 2),
			new EventExclusionRule(str_repeat('c', 32), EventExclusionIdentity::administrative('common', 'uid', 'native-owner'), 3),
		], []));
		$target = PersonalMarkTarget::event($personal, $this->selection());
		$reader = new CalendarEventProtectionProvider($this->reader($f));
		self::assertInstanceOf(\OCA\Mcp\Access\Excluding\ItemProtectionReadProvider::class, $reader);
		self::assertSame('event', $reader->family());
		$result = $f->policy->writer()->underMutex(fn () => $reader->snapshot('alice', [$target], [
			$target->key() => new EventRuleNativeContext('alice', 'native-owner', 'uid', null, false),
		]));
		self::assertSame($f->policy->revision(), $result['revision']);
		self::assertCount(3, $result['entries']);
		foreach ($result['entries'] as $entry) { self::assertSame(['id', 'type', 'rules', 'createdAt'], array_keys($entry)); }
		self::assertStringNotContainsString('native-owner', json_encode($result['entries']));
		self::assertStringNotContainsString('shared', json_encode($result['entries']));
		self::assertCount(1, $result['marks']);
		self::assertEquals($pointer, $result['marks'][0]['pointer']);
		self::assertArrayNotHasKey('protectedByAdministrator', $result['marks'][0]);
		self::assertSame(['markedByYou' => true, 'protectedByAdministrator' => true], $result['status'][$target->key()]);
		$otherOwner = $f->policy->writer()->underMutex(fn () => $reader->snapshot('alice', [$target], [
			$target->key() => new EventRuleNativeContext('alice', 'different-owner', 'uid', null, false),
		]));
		self::assertFalse($otherOwner['status'][$target->key()]['protectedByAdministrator']);
	}

	/** @return void An occurrence is protected by a series rule or its exact RID; a series mark is not an exact occurrence mark. */
	public function testOccurrenceStatusUsesExactPersonalTargetAndEffectiveAdministrativeDenial(): void {
		$f = new EventRuleFixture($this);
		$base = EventExclusionIdentity::personal('alice', 'uid');
		$rid = OccurrenceRecurrenceId::date('20261201');
		$identity = new OccurrenceExclusionIdentity($base, $rid);
		$f->seed($f->document->encode([
			new EventExclusionRule(str_repeat('a', 32), $base, 1),
			new EventExclusionRule(str_repeat('b', 32), new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('scheduled', 'uid', null), $rid), 2),
		], []));
		$target = PersonalMarkTarget::occurrence($identity, new PersonalOccurrenceSelection($this->selection(), $rid));
		$result = $f->policy->writer()->underMutex(fn () => $this->reader($f)->snapshot('occurrence', 'alice', [$target], [
			$target->key() => new EventRuleNativeContext('alice', 'native-owner', 'uid', $rid, true),
		]));
		self::assertCount(1, $result['entries']);
		self::assertSame([], $result['marks']);
		self::assertSame(['markedByYou' => false, 'protectedByAdministrator' => true], $result['status'][$target->key()]);
	}

	/** @return void Missing selection is a bad request; missing/divergent prepared facts and corrupt documents never produce false status. */
	public function testMissingOrDivergentStatusFactsFailClosed(): void {
		$f = new EventRuleFixture($this);
		$identity = EventExclusionIdentity::personal('alice', 'uid');
		$reader = $this->reader($f);
		try { $reader->snapshot('event', 'alice', [PersonalMarkTarget::event($identity)], []); self::fail('Missing selection accepted'); }
		catch (InvalidArgumentException) {}
		$target = PersonalMarkTarget::event($identity, $this->selection());
		foreach ([[], [$target->key() => new EventRuleNativeContext('bob', 'owner', 'uid', null, false)]] as $contexts) {
			try { $f->policy->writer()->underMutex(fn () => $reader->snapshot('event', 'alice', [$target], $contexts)); self::fail('Missing/foreign facts became false'); }
			catch (PolicyUnavailable) {}
		}
		$f->seed('{"v":999,"rules":[],"admissionRefs":[]}');
		$this->expectException(PolicyUnavailable::class);
		$f->policy->writer()->underMutex(fn () => $reader->snapshot('event', 'alice', [], []));
	}

	/** @param EventRuleFixture $f Same config/state connection. @return EventRuleReadSnapshot Local provider helper without a transaction engine. */
	private function reader(EventRuleFixture $f): EventRuleReadSnapshot {
		return new EventRuleReadSnapshot(new EventRuleConfig($f->config, $f->document), $f->document, $f->policy->state);
	}

	/** @return PersonalEventSelection Native pointer and bounded window; no native I/O happens inside this test's mutex. */
	private function selection(): PersonalEventSelection {
		return new PersonalEventSelection('shared', 'event.ics', 'uid', new PersonalEventQuery(
			new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-02T00:00:00Z')));
	}
}
