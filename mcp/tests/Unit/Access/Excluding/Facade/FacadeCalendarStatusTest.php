<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Facade;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\{ItemProtectionReadProvider, ItemProtectionSnapshotReader};
use OCA\Mcp\Access\Excluding\Events\{CalendarEventProtectionProvider, CalendarOccurrenceProtectionProvider, EventExclusionIdentity, EventExclusionRule, EventRuleConfig, EventRuleNativeContext, EventRuleNativePreparation, EventRulePreparations, EventRuleReadSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId, PersonalEventSelection, PersonalEventQuery, PersonalOccurrenceSelection};
use OCA\Mcp\Access\Excluding\Facade\FacadeTargets;
use OCA\Mcp\Access\Excluding\Personal\{PersonalMarkTarget, PersonalMarksFacade};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;

/** Facade status composes exact native contexts with real Calendar policy providers under the shared engine. */
final class FacadeCalendarStatusTest extends TestCase {
	/** @return void Series or exact RID protects an occurrence; a personal series mark is not an exact occurrence mark. */
	public function testOccurrenceStatusComposesSeriesAndExactRidWithNativeOwner(): void {
		foreach (['series', 'same', 'other'] as $case) {
			$f = new FacadeFixture($this);
			$base = EventExclusionIdentity::personal('alice', 'uid');
			$admin = EventExclusionIdentity::administrative('common', 'uid', 'shared-owner');
			$rid = OccurrenceRecurrenceId::date('20261201');
			$rule = $case === 'series' ? $admin : new OccurrenceExclusionIdentity($admin,
				$case === 'same' ? $rid : OccurrenceRecurrenceId::date('20261202'));
			$f->events->seed($f->events->document->encode([
				new EventExclusionRule(str_repeat('a', 32), $base, 1),
				new EventExclusionRule(str_repeat('b', 32), $rule, 2),
			], []));
			$selection = new PersonalEventSelection('shared', 'event.ics', 'uid', new PersonalEventQuery(
				new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-02T00:00:00Z'),
			));
			$target = PersonalMarkTarget::occurrence(new OccurrenceExclusionIdentity($base, $rid), new PersonalOccurrenceSelection($selection, $rid));
			$view = new EventRuleReadSnapshot(new EventRuleConfig($f->events->config, $f->events->document), $f->events->document, $f->events->policy->state);
			$cards = $this->createMock(ItemProtectionReadProvider::class);
			$cards->method('family')->willReturn('card');
			$cards->method('snapshot')->willReturn(['revision' => '0', 'entries' => [], 'marks' => [], 'status' => []]);
			$reader = new ItemProtectionSnapshotReader($f->events->policy->writer(), [$cards, new CalendarEventProtectionProvider($view), new CalendarOccurrenceProtectionProvider($view)]);
			$facade = new PersonalMarksFacade($f->session, $reader, new FacadeTargets($f->native, $f->preparations),
				$f->cards, $f->events->commands, $f->receipts());
			self::assertSame(['markedByYou' => false, 'protectedByAdministrator' => $case !== 'other'], $facade->status('alice', [$target])[$target->key()]);
		}
	}

	/** @return void Native facts for a different selected UID never reach the policy snapshot. */
	public function testDivergentNativeContextFailsBeforeThePolicyRead(): void {
		$f = new FacadeFixture($this);
		$provider = $this->createMock(EventRuleNativePreparation::class);
		$provider->method('family')->willReturn('series');
		$provider->method('prepare')->willReturn(new EventRuleNativeContext('alice', 'owner', 'other-uid', null, false));
		$selection = new PersonalEventSelection('shared', 'event.ics', 'uid', new PersonalEventQuery(
			new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-02T00:00:00Z'),
		));
		$target = PersonalMarkTarget::event(EventExclusionIdentity::personal('alice', 'uid'), $selection);
		$facade = new PersonalMarksFacade($f->session, $f->reader, new FacadeTargets($f->native, new EventRulePreparations([$provider])),
			$f->cards, $f->events->commands, $f->receipts());
		try {
			$facade->status('alice', [$target]);
			self::fail('Divergent native context admitted');
		} catch (PolicyUnavailable) {
			self::assertSame(0, $f->reads);
		}
	}
}
