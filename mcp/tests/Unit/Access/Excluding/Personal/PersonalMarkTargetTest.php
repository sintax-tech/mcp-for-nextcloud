<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\Excluding\Personal;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\AdministrativeItemRule;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * UI-SC contract v2 (agreed with EX-2a/b/c): what an owner marks is personal, what an administrator adds is
 * administrative, and the two never cross. A personal mark is never promoted to an administrative rule; an occurrence
 * reaches the administrator only through the owner's explicit, opaque protection reference.
 *
 * Runs once EX-2b and EX-2c (EventExclusionIdentity, OccurrenceExclusionIdentity) are integrated before UI-SC.
 */
final class PersonalMarkTargetTest extends TestCase {
	public function testACardIsMarkedByItsCanonicalId(): void {
		$target = PersonalMarkTarget::card('42');
		$this->assertSame([PersonalMarkTarget::CARD, '42', 'deck.card:42'], [$target->kind, $target->cardId, $target->key()]);
	}

	/** @return array<string, array{string}> */
	public static function invalidCardIds(): array {
		return ['zero' => ['0'], 'leading zero' => ['042'], 'overflow' => ['9223372036854775808'], 'negative' => ['-1'], 'text' => ['abc'], 'empty' => ['']];
	}

	#[DataProvider('invalidCardIds')]
	public function testAnyOtherCardIdIsRefused(string $id): void {
		$this->expectException(InvalidArgumentException::class);
		PersonalMarkTarget::card($id);
	}

	public function testAnEventOrOccurrenceIsMarkedOnlyWithAPersonalIdentity(): void {
		$personal = EventExclusionIdentity::personal('alice', 'series-1@cloud.example');
		$this->assertSame($personal->key(), PersonalMarkTarget::event($personal)->key());
		$occurrence = new OccurrenceExclusionIdentity($personal, OccurrenceRecurrenceId::date('20261215'));
		$this->assertSame($occurrence->key(), PersonalMarkTarget::occurrence($occurrence)->key());
		$this->assertNotSame(PersonalMarkTarget::event($personal)->key(), PersonalMarkTarget::occurrence($occurrence)->key());
	}

	public function testAnAdministrativeIdentityIsNeverAPersonalMark(): void {
		foreach ([EventExclusionIdentity::administrative('scheduled', 'series-1@cloud.example', null), EventExclusionIdentity::administrative('common', 'series-1@cloud.example', 'alice')] as $admin) {
			foreach ([fn () => PersonalMarkTarget::event($admin), fn () => PersonalMarkTarget::occurrence(new OccurrenceExclusionIdentity($admin, OccurrenceRecurrenceId::date('20261215')))] as $call) {
				try {
					$call();
					$this->fail('Administrative identity accepted as a personal mark');
				} catch (InvalidArgumentException) {
					$this->addToAssertionCount(1);
				}
			}
		}
	}

	public function testAnAdministrativeRuleNeverTakesAPersonalIdentity(): void {
		$this->assertSame(AdministrativeItemRule::EVENT, AdministrativeItemRule::event(EventExclusionIdentity::administrative('scheduled', 'u@x', null))->kind);
		$this->expectException(InvalidArgumentException::class);
		AdministrativeItemRule::event(EventExclusionIdentity::personal('alice', 'u@x'));
	}

	public function testAnOccurrenceReachesTheAdministratorOnlyByItsOpaqueReference(): void {
		$rule = AdministrativeItemRule::occurrenceFromReference('or-8f1c2e7a');
		$this->assertSame([AdministrativeItemRule::OCCURRENCE, 'or-8f1c2e7a', null, null], [$rule->kind, $rule->reference, $rule->event, $rule->cardId]);
		foreach (['', str_repeat('r', 129), "or-8f1c\n2e7a", 'or 8f1c', "or-\0"] as $invalid) {
			try {
				AdministrativeItemRule::occurrenceFromReference($invalid);
				$this->fail('Malformed reference accepted');
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testAnAdministrativeCardRuleTakesTheSameCanonicalIds(): void {
		$this->assertSame('42', AdministrativeItemRule::card('42')->cardId);
		$this->expectException(InvalidArgumentException::class);
		AdministrativeItemRule::card('042');
	}
}
