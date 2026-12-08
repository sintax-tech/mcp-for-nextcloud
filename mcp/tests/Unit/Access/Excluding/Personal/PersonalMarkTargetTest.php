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
	/**
	 * Exercise test a card is marked by its canonical id.
	 * @return void No value is returned.
	 */
	public function testACardIsMarkedByItsCanonicalId(): void {
		$target = PersonalMarkTarget::card('42');
		$this->assertSame([PersonalMarkTarget::CARD, '42', 'deck.card:42'], [$target->kind, $target->cardId, $target->key()]);
	}

	/** @return array<string, array{string}> */
	public static function invalidCardIds(): array {
		return ['zero' => ['0'], 'leading zero' => ['042'], 'overflow' => ['9223372036854775808'], 'negative' => ['-1'], 'text' => ['abc'], 'empty' => ['']];
	}

	/**
	 * Exercise test any other card id is refused.
	 * @param string $id Argument for this focused test any other card id is refused operation.
	 * @return void No value is returned.
	 */
	#[DataProvider('invalidCardIds')]
	public function testAnyOtherCardIdIsRefused(string $id): void {
		$this->expectException(InvalidArgumentException::class);
		PersonalMarkTarget::card($id);
	}

	/**
	 * Exercise test an event or occurrence is marked only with a personal identity.
	 * @return void No value is returned.
	 */
	public function testAnEventOrOccurrenceIsMarkedOnlyWithAPersonalIdentity(): void {
		$personal = EventExclusionIdentity::personal('alice', 'series-1@cloud.example');
		$this->assertSame($personal->key(), PersonalMarkTarget::event($personal)->key());
		$occurrence = new OccurrenceExclusionIdentity($personal, OccurrenceRecurrenceId::date('20261215'));
		$this->assertSame($occurrence->key(), PersonalMarkTarget::occurrence($occurrence)->key());
		$this->assertNotSame(PersonalMarkTarget::event($personal)->key(), PersonalMarkTarget::occurrence($occurrence)->key());
	}

	/**
	 * Exercise test an administrative identity is never a personal mark.
	 * @return void No value is returned.
	 */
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

	/**
	 * Coordinator decision 01/12: mark() rereads the exact native selection; status and key use the identity only.
	 * @return void No value is returned.
	 */
	public function testAnEventOrOccurrenceCarriesItsNativeSelectionOfTheSameItem(): void {
		$query = new \OCA\Mcp\Access\Excluding\Events\PersonalEventQuery(new \DateTimeImmutable('2026-12-01T00:00:00Z'), new \DateTimeImmutable('2027-02-28T00:00:00Z'));
		$selection = new \OCA\Mcp\Access\Excluding\Events\PersonalEventSelection('team', 'retro.ics', 'retro@cloud.example', $query);
		$personal = EventExclusionIdentity::personal('alice', 'retro@cloud.example');
		$event = PersonalMarkTarget::event($personal, $selection);
		$this->assertSame([$selection, $personal->key()], [$event->selection, $event->key()]);
		$this->assertSame(PersonalMarkTarget::event($personal)->key(), $event->key(), 'status keys ignore the selection');

		$rid = OccurrenceRecurrenceId::date('20261215');
		$occurrenceSelection = new \OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection($selection, $rid);
		$occurrence = PersonalMarkTarget::occurrence(new OccurrenceExclusionIdentity($personal, $rid), $occurrenceSelection);
		$this->assertSame($occurrenceSelection, $occurrence->selection);

		foreach ([
			fn () => PersonalMarkTarget::event(EventExclusionIdentity::personal('alice', 'other@cloud.example'), $selection),
			fn () => PersonalMarkTarget::occurrence(new OccurrenceExclusionIdentity($personal, OccurrenceRecurrenceId::date('20261216')), $occurrenceSelection),
			fn () => PersonalMarkTarget::occurrence(new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'other@cloud.example'), $rid), $occurrenceSelection),
		] as $index => $call) {
			try {
				$call();
				$this->fail("Selection of another item accepted in case $index");
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	/**
	 * Exercise test an administrative rule never takes a personal identity.
	 * @return void No value is returned.
	 */
	public function testAnAdministrativeRuleNeverTakesAPersonalIdentity(): void {
		$this->assertSame(AdministrativeItemRule::EVENT, AdministrativeItemRule::event(EventExclusionIdentity::administrative('scheduled', 'u@x', null))->kind);
		$this->expectException(InvalidArgumentException::class);
		AdministrativeItemRule::event(EventExclusionIdentity::personal('alice', 'u@x'));
	}

	/**
	 * Exercise test an occurrence reaches the administrator only by its opaque reference.
	 * @return void No value is returned.
	 */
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

	/**
	 * Exercise test an administrative card rule takes the same canonical ids.
	 * @return void No value is returned.
	 */
	public function testAnAdministrativeCardRuleTakesTheSameCanonicalIds(): void {
		$this->assertSame('42', AdministrativeItemRule::card('42')->cardId);
		$this->expectException(InvalidArgumentException::class);
		AdministrativeItemRule::card('042');
	}
}
