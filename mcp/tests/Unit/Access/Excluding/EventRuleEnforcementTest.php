<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleConfig, EventRuleDocument, EventRuleEnforcement, EventRuleRegistry, EventRuleSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** One complete policy snapshot per operation, reused by series/occurrence checks without native or parallel storage reads. */
final class EventRuleEnforcementTest extends TestCase {
	/** @return void Organizer-like personal UID stays actor-local; administrative common/global predicates retain their exact scopes. */
	public function testOneConfigReadFeedsAllActorAndOwnerPredicates(): void {
		$raw = $this->document()->encode([
			new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'same-uid'), 1),
			new EventExclusionRule(str_repeat('b', 32), EventExclusionIdentity::administrative('common', 'common-uid', 'native-owner'), 1),
			new EventExclusionRule(str_repeat('c', 32), EventExclusionIdentity::administrative('scheduled', 'global-uid', null), 1),
		], []);
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::once())->method('clearCache')->with(false);
		$config->expects(self::once())->method('hasKey')->with('mcp', EventRuleConfig::KEY, null)->willReturn(true);
		$config->expects(self::once())->method('getValueString')->with('mcp', EventRuleConfig::KEY, '', true)->willReturn($raw);
		$config->expects(self::never())->method('setValueString');
		$snapshot = (new EventRuleEnforcement(new EventRuleConfig($config, $this->document())))->snapshot();
		self::assertTrue($snapshot->excludesSeries('alice', 'native-owner', 'same-uid'));
		self::assertFalse($snapshot->excludesSeries('bob', 'native-owner', 'same-uid'));
		self::assertTrue($snapshot->excludesSeries('bob', 'native-owner', 'common-uid'));
		self::assertFalse($snapshot->excludesSeries('bob', 'different-owner', 'common-uid'));
		self::assertTrue($snapshot->excludesSeries('bob', 'different-owner', 'global-uid'));
		self::assertTrue($snapshot->excludesOccurrence('bob', 'different-owner', 'global-uid', OccurrenceRecurrenceId::date('20261201')));
	}

	/** @return void Typed original RIDs affect only their occurrence; internal split admission sees only applicable bounded RIDs. */
	public function testOccurrenceChecksAndApplicableIdsUseOriginalTypedIdentity(): void {
		$date = OccurrenceRecurrenceId::date('20261201');
		$instant = OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-12-01T00:00:00Z'));
		$raw = $this->document()->encode([
			new EventExclusionRule(str_repeat('a', 32), new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'uid'), $date), 1),
			new EventExclusionRule(str_repeat('b', 32), new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('common', 'uid', 'native-owner'), $instant), 1),
		], []);
		$snapshot = EventRuleSnapshot::fromRaw($raw);
		self::assertFalse($snapshot->excludesSeries('alice', 'native-owner', 'uid'));
		self::assertTrue($snapshot->excludesOccurrence('alice', 'native-owner', 'uid', $date));
		self::assertFalse($snapshot->excludesOccurrence('bob', 'native-owner', 'uid', $date));
		self::assertTrue($snapshot->excludesOccurrence('bob', 'native-owner', 'uid', $instant));
		self::assertSame([$date->key(), $instant->key()], array_map(static fn ($rid) => $rid->key(), $snapshot->applicableOccurrenceIds('alice', 'native-owner', 'uid')));
		self::assertSame([], $snapshot->applicableOccurrenceIds('bob', 'different-owner', 'uid'));
	}

	/** @return void Any corrupt late rule/reference closes snapshot construction even if an earlier rule already denies the query. */
	public function testCorruptCompleteDocumentNeverProducesAPartialPredicate(): void {
		$raw = $this->document()->encode([new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'uid'), 1)], []);
		$value = json_decode($raw, true);
		$value['admissionRefs'][] = ['ref' => 'private-malformed'];
		$this->expectException(PolicyUnavailable::class);
		EventRuleSnapshot::fromRaw(json_encode($value));
	}

	/** @return EventRuleDocument Closed series+occurrence registry, including all admission references. */
	private function document(): EventRuleDocument { return new EventRuleDocument(EventRuleRegistry::calendar()); }
}
