<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Settings\PersonalMarks;

use OCA\Mcp\Access\Excluding\CollectionExclusionActivation;
use OCA\Mcp\Access\Excluding\Cards\CardRuleActivation;
use OCA\Mcp\Access\Excluding\Events\EventRuleActivation;
use OCA\Mcp\Access\Policy\ScopeInactive;
use OCA\Mcp\Settings\PersonalMarks\ItemProtectionAvailability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A partially composed family must never expose another family's native picker or private policy. */
final class ItemProtectionAvailabilityTest extends TestCase {
	/** @return iterable<string,array{bool,bool,bool}> Each individual production switch can close the common route. */
	public static function closedFamilies(): iterable {
		yield 'collections' => [false, true, true];
		yield 'cards' => [true, false, true];
		yield 'calendar' => [true, true, false];
	}

	/**
	 * @param bool $collections Collection switch.
	 * @param bool $cards Card switch.
	 * @param bool $events Calendar switch.
	 * @return void
	 */
	#[DataProvider('closedFamilies')]
	public function testAnyClosedFamilyRefusesTheJointUi(bool $collections, bool $cards, bool $events): void {
		$gate = new ItemProtectionAvailability(new CollectionExclusionActivation($collections), new CardRuleActivation($cards), new EventRuleActivation($events));
		$this->expectException(ScopeInactive::class);
		$gate->assertOpen();
	}
}
