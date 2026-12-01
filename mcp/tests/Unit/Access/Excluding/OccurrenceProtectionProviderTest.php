<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\{CalendarOccurrenceProtectionProvider, EventExclusionIdentity, EventExclusionRule, EventRuleConfig, EventRuleNativeContext, EventRuleReadSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId, PersonalEventPointer, PersonalEventQuery, PersonalEventSelection, PersonalOccurrenceSelection};
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Occurrence provider uses the shared local snapshot, partitioning listings while retaining effective series denial. */
final class OccurrenceProtectionProviderTest extends TestCase {
	/** @return iterable<string,array{bool,bool}> Administrative series, exact occurrence and another occurrence. */
	public static function protections(): iterable {
		yield 'series protects occurrence' => [true, true];
		yield 'exact RID protects occurrence' => [false, true];
		yield 'another RID does not protect occurrence' => [false, false];
	}

	/** @return void Local projections preserve one revision, own marks and exact status without exposing native identity to admin. */
	#[DataProvider('protections')]
	public function testOccurrencePartitionAndPreparedStatusShareTheExistingSnapshot(bool $series, bool $sameRid): void {
		$f = new EventRuleFixture($this);
		$rid = OccurrenceRecurrenceId::date('20261201');
		$base = EventExclusionIdentity::personal('alice', 'private-uid');
		$identity = new OccurrenceExclusionIdentity($base, $rid);
		$pointer = new PersonalEventPointer('shared-calendar', 'private-object.ics');
		$admin = EventExclusionIdentity::administrative('common', 'private-uid', 'native-owner');
		$adminRule = $series ? $admin : new OccurrenceExclusionIdentity($admin, $sameRid ? $rid : OccurrenceRecurrenceId::date('20261202'));
		$f->seed($f->document->encode([
			new EventExclusionRule(str_repeat('a', 32), $identity, 1, $pointer),
			new EventExclusionRule(str_repeat('b', 32), $base, 2, $pointer),
			new EventExclusionRule(str_repeat('c', 32), new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('bob', 'private-uid'), $rid), 3),
			new EventExclusionRule(str_repeat('d', 32), $adminRule, 4),
		], []));
		$selection = new PersonalOccurrenceSelection(new PersonalEventSelection('shared-calendar', 'private-object.ics', 'private-uid', new PersonalEventQuery(
			new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-03T00:00:00Z'),
		)), $rid);
		$target = PersonalMarkTarget::occurrence($identity, $selection);
		$provider = $this->provider($f);
		$raw = $f->raw();
		$rows = $f->policy->eventRows();
		$result = $f->policy->writer()->underMutex(fn () => $provider->snapshot('alice', [$target], [
			$target->key() => new EventRuleNativeContext('alice', 'native-owner', 'private-uid', $rid, false),
		]));
		self::assertSame('occurrence', $provider->family());
		self::assertSame($f->policy->revision(), $result['revision']);
		self::assertCount($series ? 2 : 3, $result['entries']);
		foreach ($result['entries'] as $entry) self::assertSame(['id', 'type', 'rules', 'createdAt'], array_keys($entry));
		foreach (['private-uid', 'native-owner', 'alice', 'bob', 'shared-calendar', $rid->key()] as $private) {
			self::assertStringNotContainsString($private, json_encode($result['entries'], JSON_THROW_ON_ERROR));
		}
		self::assertCount(1, $result['marks']);
		self::assertSame(str_repeat('a', 32), $result['marks'][0]['id']);
		self::assertSame($rid->key(), $result['marks'][0]['rid']);
		self::assertEquals($pointer, $result['marks'][0]['pointer']);
		self::assertArrayNotHasKey('protectedByAdministrator', $result['marks'][0]);
		self::assertSame([$target->key() => ['markedByYou' => true, 'protectedByAdministrator' => $sameRid]], $result['status']);
		self::assertSame($raw, $f->raw());
		self::assertSame($rows, $f->policy->eventRows());
	}

	/** @return void Corruption in another Calendar family fails the whole local document before any occurrence list. */
	public function testCorruptSeriesCannotBecomePartialOccurrenceListing(): void {
		$f = new EventRuleFixture($this);
		$f->seed('{"v":1,"rules":[{"ruleId":"' . str_repeat('a', 32) . '","family":"series","identity":{"kind":"unknown"},"createdAt":1}],"admissionRefs":[]}');
		$this->expectException(PolicyUnavailable::class);
		$f->policy->writer()->underMutex(fn () => $this->provider($f)->snapshot('alice', []));
	}

	/** @param EventRuleFixture $f Existing shared policy/config connection. @return CalendarOccurrenceProtectionProvider Thin occurrence projection. */
	private function provider(EventRuleFixture $f): CalendarOccurrenceProtectionProvider {
		return new CalendarOccurrenceProtectionProvider(new EventRuleReadSnapshot(new EventRuleConfig($f->config, $f->document), $f->document, $f->policy->state));
	}
}
