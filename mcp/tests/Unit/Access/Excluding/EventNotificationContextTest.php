<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventNotificationContext, EventNotificationSource, EventRuleDocument, EventRuleIdentity, EventRuleRegistry, EventRuleSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;

/** Hashed reminders have no recoverable owner/RID: the immutable native context enforces the ratified conservative boundary. */
final class EventNotificationContextTest extends TestCase {
	/** @return void Personal/global matching runs without common rules and does not enumerate owners unnecessarily. */
	public function testPersonalAndGlobalHashRulesNeedNoNativeOwnerRead(): void {
		$source = $this->createMock(EventNotificationSource::class);
		$source->expects(self::never())->method('possibleOwners');
		$personal = EventNotificationContext::fromSource('alice', $this->snapshot(EventExclusionIdentity::personal('alice', 'uid')), $source);
		self::assertSame('not_required', $personal->ownersState);
		self::assertFalse($personal->allows('alice', 'dav', hash('sha256', 'uid')));
		self::assertTrue($personal->allows('alice', 'dav', hash('sha256', 'other')));
		$otherActor = EventNotificationContext::fromSource('bob', $this->snapshot(EventExclusionIdentity::personal('alice', 'uid')), $source);
		self::assertTrue($otherActor->allows('bob', 'dav', hash('sha256', 'uid')));
		$global = EventNotificationContext::fromSource('bob', $this->snapshot(EventExclusionIdentity::administrative('scheduled', 'uid', null)), $source);
		self::assertFalse($global->allows('bob', 'dav', hash('sha256', 'uid')));
	}

	/** @return void Common rules match only a native possible owner; an occurrence rule conservatively suppresses its whole hashed reminder. */
	public function testCommonHashRuleRequiresResolvedPossibleOwner(): void {
		$rule = new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('common', 'uid', 'bob'), OccurrenceRecurrenceId::date('20261201'));
		foreach ([['bob'], ['carol']] as $owners) {
			$source = $this->createMock(EventNotificationSource::class);
			$source->expects(self::once())->method('possibleOwners')->with('alice')->willReturn($owners);
			$context = EventNotificationContext::fromSource('alice', $this->snapshot($rule), $source);
			self::assertSame('resolved', $context->ownersState);
			self::assertSame($owners === ['carol'], $context->allows('alice', 'dav', hash('sha256', 'uid')));
			self::assertTrue($context->allows('alice', 'dav', hash('sha256', 'other')));
		}
	}

	/** @return void Unknown type/ID closes only when item policy applies; a context can never be reused under another actor. */
	public function testUnresolvableAndActorMismatchFailClosed(): void {
		$source = $this->createMock(EventNotificationSource::class);
		$context = EventNotificationContext::fromSource('alice', $this->snapshot(EventExclusionIdentity::personal('alice', 'uid')), $source);
		self::assertFalse($context->allows('alice', 'dav', 'unknown-id'));
		self::assertFalse($context->allows('alice', 'unknown-type', hash('sha256', 'uid')));
		$this->expectException(PolicyUnavailable::class);
		$context->allows('bob', 'dav', hash('sha256', 'uid'));
	}

	/** @return void Failed native owner resolution never becomes an empty owner set or leaks private details. */
	public function testIndeterminateOwnersNeverBecomeAnEmptyAuthoritySet(): void {
		$source = $this->createMock(EventNotificationSource::class);
		$source->method('possibleOwners')->willThrowException(new \RuntimeException('private-owner'));
		try { EventNotificationContext::fromSource('alice', $this->snapshot(EventExclusionIdentity::administrative('common', 'uid', 'bob')), $source); self::fail('Owner failure became no exclusion'); }
		catch (PolicyUnavailable $error) {
			self::assertNull($error->getPrevious());
			self::assertStringNotContainsString('private-owner', $error->getMessage());
		}
	}

	/** @param EventRuleIdentity $identity Complete strict item rule. @return EventRuleSnapshot One complete snapshot. */
	private function snapshot(EventRuleIdentity $identity): EventRuleSnapshot {
		return EventRuleSnapshot::fromRaw((new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []));
	}
}
