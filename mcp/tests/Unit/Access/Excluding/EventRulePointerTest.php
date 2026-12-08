<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleNativeContext, OccurrenceExclusionIdentity, OccurrenceRecurrenceId, PersonalEventPointer};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;

/** Personal native locators are strict metadata and never change the scope identity or administrative projection. */
final class EventRulePointerTest extends TestCase {
	/** @return void A pointer round-trips outside identity; old personal records without it remain unavailable locators. */
	public function testPersonalPointerIsSeparateFromTheStableKey(): void {
		$identity = EventExclusionIdentity::personal('alice', 'uid');
		$pointer = new PersonalEventPointer('shared-calendar', 'selected.ics');
		$rule = new EventExclusionRule(str_repeat('a', 32), $identity, 1, $pointer);
		$document = new EventRuleDocument();
		$raw = $document->encode([$rule], []);
		$value = json_decode($raw, true)['rules'][0];
		self::assertSame(['calendarUri' => 'shared-calendar', 'objectUri' => 'selected.ics'], $value['pointer']);
		self::assertArrayNotHasKey('pointer', $value['identity']);
		$decoded = $document->decode($raw)['rules'][0];
		self::assertEquals($pointer, $decoded->pointer);
		self::assertSame($identity->key(), $decoded->identity->key());
		$old = $document->decode($document->encode([new EventExclusionRule(str_repeat('b', 32), $identity, 1)], []));
		self::assertNull($old['rules'][0]->pointer);
	}

	/** @return void Administrative identities cannot store a private locator; missing/extra/wrong pointer fields close the read. */
	public function testInvalidOrAdministrativePointersFailClosed(): void {
		try {
			new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::administrative('scheduled', 'uid', null), 1, new PersonalEventPointer('private', 'private.ics'));
			self::fail('Administrative locator accepted');
		} catch (InvalidArgumentException) {}
		$document = new EventRuleDocument();
		$raw = $document->encode([new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'uid'), 1)], []);
		foreach ([null, [], ['calendarUri' => 'private'], ['calendarUri' => 'private', 'objectUri' => 'event.ics', 'owner' => 'bob'],
			['calendarUri' => '', 'objectUri' => 'event.ics']] as $pointer) {
			$value = json_decode($raw, true);
			$value['rules'][0]['pointer'] = $pointer;
			try { $document->decode(json_encode($value)); self::fail('Malformed pointer accepted'); }
			catch (PolicyUnavailable $error) { self::assertNull($error->getPrevious()); }
		}
	}

	/** @return void Native read context retains owner independently of actor/organizer and keys DATE versus instant distinctly. */
	public function testNativeStatusContextUsesTheExistingExactIdentityKeys(): void {
		$series = new EventRuleNativeContext('alice', 'native-owner', 'uid', null, true);
		self::assertSame('native-owner', $series->ownerId);
		self::assertSame(EventExclusionIdentity::personal('alice', 'uid')->key(), $series->key());
		$rid = OccurrenceRecurrenceId::date('20261201');
		$occurrence = new EventRuleNativeContext('alice', 'native-owner', 'uid', $rid, false);
		self::assertSame((new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'uid'), $rid))->key(), $occurrence->key());
		self::assertNotSame($series->key(), $occurrence->key());
	}
}
