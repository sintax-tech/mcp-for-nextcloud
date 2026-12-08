<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleLimit};
use PHPUnit\Framework\TestCase;

/** Per-layer mutations never turn a private actor+UID into an administrative rule. */
final class EventRuleCommandsTest extends TestCase {
	/** @return void Personal and administrative rules are dated by the single mutex clock, without another clock read. */
	public function testNewRulesUseTheMutexTimestamp(): void {
		$f = new EventRuleFixture($this); $firstTime = $f->policy->now;
		$f->commands->addPersonal($f->policy->revision(), 'alice', EventExclusionIdentity::personal('alice', 'personal-uid'), static fn () => null);
		self::assertSame(1, $f->clockReads);
		self::assertSame($firstTime, $f->document->decode($f->raw())['rules'][0]->createdAt);
		++$f->policy->now;
		$f->commands->addAdministrative($f->policy->revision(), 'root', EventExclusionIdentity::administrative('scheduled', 'admin-uid', null));
		self::assertSame(2, $f->clockReads);
		self::assertSame($f->policy->now, $f->document->decode($f->raw())['rules'][1]->createdAt);
	}

	/** @return void Organizer-like UID stays actor-local; personal removal cannot touch another layer or actor. */
	public function testPersonalMarksRemainSeparateFromOtherActorsAndAdministration(): void {
		$f = new EventRuleFixture($this);
		$a = $f->commands->addPersonal($f->policy->revision(), 'alice', EventExclusionIdentity::personal('alice', 'organizer-uid'), static fn () => null);
		$b = $f->commands->addPersonal($a['revision'], 'bob', EventExclusionIdentity::personal('bob', 'organizer-uid'), static fn () => null);
		$c = $f->commands->addAdministrative($b['revision'], 'root', EventExclusionIdentity::administrative('scheduled', 'organizer-uid', null));
		$rules = $f->document->decode($f->raw())['rules'];
		self::assertCount(3, $rules);
		foreach ([$rules[1]->id, $rules[2]->id, str_repeat('f', 32)] as $id) {
			try { $f->commands->removePersonal($c['revision'], 'alice', $id); self::fail('Foreign or admin removal accepted'); }
			catch (InvalidArgumentException $error) { self::assertSame('Event rule unavailable', $error->getMessage()); }
		}
		$removed = $f->commands->removePersonal($c['revision'], 'alice', $rules[0]->id);
		self::assertTrue($removed['changed']);
		self::assertSame(['bob', null], array_map(static fn ($rule) => $rule->identity->baseIdentity()->subjectId, $f->document->decode($f->raw())['rules']));
	}

	/** @return void Personal foreign identities and admin additions of private identities fail before native work. */
	public function testWrongLayerAndActorCannotBeSubmitted(): void {
		$f = new EventRuleFixture($this);
		$revision = $f->policy->revision();
		foreach ([EventExclusionIdentity::personal('bob', 'uid'), EventExclusionIdentity::administrative('scheduled', 'uid', null)] as $identity) {
			try { $f->commands->addPersonal($revision, 'alice', $identity, static fn () => self::fail('Wrong layer reached native admission')); self::fail('Wrong personal identity admitted'); }
			catch (InvalidArgumentException $error) { self::assertSame('Event rule unavailable', $error->getMessage()); }
		}
		try { $f->commands->addAdministrative($revision, 'root', EventExclusionIdentity::personal('alice', 'uid')); self::fail('Personal promoted'); }
		catch (InvalidArgumentException $error) { self::assertSame('Event rule unavailable', $error->getMessage()); }
		self::assertNull($f->raw());
		self::assertSame($revision, $f->policy->revision());
	}

	/** @return void Admin can remove an opaque personal record; output never contains its account or event identity. */
	public function testAdministrativeRemovalReturnsOnlyOpaqueCommitMetadata(): void {
		$f = new EventRuleFixture($this);
		$a = $f->commands->addPersonal($f->policy->revision(), 'alice', EventExclusionIdentity::personal('alice', 'private-uid'), static fn () => null);
		$id = $f->document->decode($f->raw())['rules'][0]->id;
		$result = $f->commands->removeAdministrative($a['revision'], 'root', $id);
		self::assertSame(['revision', 'changed', 'receiptId'], array_keys($result));
		self::assertStringNotContainsString('private-uid', json_encode($result));
		self::assertStringNotContainsString('alice', json_encode($result));
		self::assertSame([], $f->document->decode($f->raw())['rules']);
	}

	/** @return void A saved personal locator survives remove/undo while the identity key stays actor+UID. */
	public function testPersonalPointerIsPersistedAndRestoredWithoutChangingIdentity(): void {
		$f = new EventRuleFixture($this);
		$identity = EventExclusionIdentity::personal('alice', 'uid');
		$pointer = new \OCA\Mcp\Access\Excluding\Events\PersonalEventPointer('shared', 'event.ics');
		$a = $f->commands->addPersonal($f->policy->revision(), 'alice', $identity, static fn () => null, $pointer);
		$rule = $f->document->decode($f->raw())['rules'][0];
		self::assertEquals($pointer, $rule->pointer);
		self::assertSame($identity->key(), $rule->identity->key());
		$b = $f->commands->removePersonal($a['revision'], 'alice', $rule->id);
		$f->undo->restore($b['receiptId'], $b['revision'], 'alice', false);
		$restored = $f->document->decode($f->raw())['rules'][0];
		self::assertEquals($pointer, $restored->pointer);
		self::assertSame($identity->key(), $restored->identity->key());
	}

	/** @return void Capacity refusal occurs before any raw config write or policy revision change. */
	public function testRuleCapacityRefusesWithoutTruncationOrSideEffects(): void {
		$f = new EventRuleFixture($this);
		$rules = [];
		for ($i = 0; $i < EventRuleDocument::MAX_ENTRIES; $i++) {
			$rules[] = new EventExclusionRule(str_pad(dechex($i + 1), 32, '0', STR_PAD_LEFT), EventExclusionIdentity::administrative('scheduled', 'event-' . $i, null), $f->policy->now);
		}
		$f->seed($f->document->encode($rules, []));
		$raw = $f->raw();
		$revision = $f->policy->revision();
		try { $f->commands->addAdministrative($revision, 'root', EventExclusionIdentity::administrative('common', 'overflow', 'bob')); self::fail('Overflow accepted'); }
		catch (EventRuleLimit) {}
		self::assertSame($raw, $f->raw());
		self::assertSame($revision, $f->policy->revision());
		self::assertSame([], $f->policy->eventRows());
	}
}
