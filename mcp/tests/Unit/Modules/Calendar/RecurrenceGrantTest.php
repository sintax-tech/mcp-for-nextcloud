<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Creation\RecurringSeries;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/**
 * calendar.recurrence (1.5.0) is a new grant: denied on a clean installation, still denied after an upgrade for a user
 * and a group that had every earlier Calendar operation (the old Full level included), never written by reading the
 * saved policy, and only an explicit grant of that operation allows it.
 */
final class RecurrenceGrantTest extends TestCase {
	/** Calendar operations published before 1.5.0, the old Full level included. */
	private const LEGACY = ['read', 'create', 'edit', 'move', 'delete', 'transfer', 'availability'];

	/**
	 * @return void the series operation keeps its published catalog position and remains denied by default
	 */
	public function testNewOperationIsCatalogedAndDeniedByDefault(): void {
		self::assertSame('recurrence', RecurringSeries::OPERATION);
		self::assertSame([...self::LEGACY, 'recurrence', 'subscriptions', 'occurrence.edit', 'occurrence.delete', 'series.split', 'external_guests'], GrantCatalog::CATALOG['calendar']);
		self::assertTrue(GrantPolicy::inCatalog('calendar', 'recurrence'));
		self::assertFalse(GrantPolicy::defaultGranted('calendar', 'recurrence'));
		$data = new InMemoryConfig();
		self::assertFalse(InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore())->granted('alice', 'calendar', 'recurrence'));
		self::assertSame([], $data->user);
	}

	/**
	 * @return void a user and a group saved with every earlier Calendar operation keep them all and stay denied for the
	 *              new one, and reading the policy rewrites nothing
	 */
	public function testUpgradeKeepsTheOldFullLevelWithoutTheNewOperation(): void {
		$data = new InMemoryConfig();
		$data->groupBackends = [new ArrayGroupBackend(static fn (): array => ['team' => ['bob']])];
		$config = $data->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		foreach (self::LEGACY as $operation) {
			$policy->setGrant('alice', 'calendar', $operation, true);
		}
		InMemoryConfig::groupPolicy($config, 'team', ['calendar' => self::LEGACY]);
		$db = InMemoryConfig::groupDatabase($config)->dbal;
		$rows = $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation');
		$saved = [$data->user, $data->app, $data->revision, $data->authEpoch];
		$state = $policy->forUsers(['alice', 'bob']);
		foreach (['alice', 'bob'] as $uid) {
			foreach (self::LEGACY as $operation) {
				self::assertTrue($policy->granted($uid, 'calendar', $operation), $uid . ' ' . $operation);
			}
			self::assertFalse($state[$uid]['grants']['calendar']['recurrence'], $uid);
			self::assertFalse($policy->granted($uid, 'calendar', 'recurrence'), $uid);
		}
		self::assertSame($saved, [$data->user, $data->app, $data->revision, $data->authEpoch]);
		self::assertSame($rows, $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation'));
	}

	/**
	 * @return void an explicit grant allows that user only, implies no other operation, and revoking it denies again
	 */
	public function testOnlyAnExplicitGrantAllowsIt(): void {
		$data = new InMemoryConfig();
		$policy = InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore());
		$policy->setGrant('alice', 'calendar', 'recurrence', true);
		self::assertTrue($policy->granted('alice', 'calendar', 'recurrence'));
		self::assertFalse($policy->granted('bob', 'calendar', 'recurrence'));
		self::assertFalse($policy->granted('alice', 'calendar', 'create'), 'calendar.recurrence alone never grants create');
		$policy->setGrant('alice', 'calendar', 'recurrence', false);
		self::assertFalse($policy->granted('alice', 'calendar', 'recurrence'));
	}

	/**
	 * @return void the admin page offers the operation in the Full level of Calendar, and nowhere lower
	 */
	public function testAdminLevelsOfferItOnlyInFull(): void {
		$source = (string)file_get_contents(dirname(__DIR__, 4) . '/src/admin/access/levels/calendar.js');
		self::assertSame(1, preg_match('/catalog\.tiers\.calendar = (\[.*\])/', $source, $match));
		$tiers = json_decode(str_replace("'", '"', $match[1]), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['read'], $tiers[0]);
		self::assertNotContains('recurrence', $tiers[1]);
		self::assertContains('recurrence', $tiers[2]);
	}
}
