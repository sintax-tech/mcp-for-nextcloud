<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\{GrantCatalog, GrantPolicy};
use OCA\Mcp\Tests\Unit\{ArrayGroupBackend, InMemoryConfig};
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/** Upgrading existing Calendar Full grants never grants external feed access. */
final class SubscriptionGrantUpgradeTest extends TestCase {
	private const OLD_FULL = ['read', 'create', 'edit', 'move', 'delete', 'transfer', 'availability', 'recurrence'];

	/** Installation and unconfigured users default to denial, without policy writes. */
	public function testInstallationDeniesSubscriptions(): void {
		self::assertContains('subscriptions', GrantCatalog::CATALOG['calendar']);
		self::assertFalse(GrantPolicy::defaultGranted('calendar', 'subscriptions'));
		$data = new InMemoryConfig();
		self::assertFalse(InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore())->granted('alice', 'calendar', 'subscriptions'));
		self::assertSame([], $data->user);
	}

	/** Persisted user and group Full cells stay unchanged when the new catalog is read after reopening policy. */
	public function testOldUserAndGroupFullStayDeniedAfterUpgrade(): void {
		$data = new InMemoryConfig();
		$data->groupBackends = [new ArrayGroupBackend(static fn (): array => ['team' => ['bob']])];
		$config = $data->mock($this);
		$old = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		foreach (self::OLD_FULL as $operation) {
			$old->setGrant('alice', 'calendar', $operation, true);
		}
		InMemoryConfig::groupPolicy($config, 'team', ['calendar' => self::OLD_FULL]);
		$db = InMemoryConfig::groupDatabase($config)->dbal;
		$rows = $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation');
		$saved = [$data->user, $data->app, $data->revision, $data->authEpoch];
		$fresh = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		foreach (['alice', 'bob', 'new-user'] as $uid) {
			self::assertFalse($fresh->granted($uid, 'calendar', 'subscriptions'));
		}
		self::assertSame($saved, [$data->user, $data->app, $data->revision, $data->authEpoch]);
		self::assertSame($rows, $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation'));
		$fresh->setGrant('alice', 'calendar', 'subscriptions', true);
		self::assertTrue($fresh->granted('alice', 'calendar', 'subscriptions'));
		self::assertFalse($fresh->granted('bob', 'calendar', 'subscriptions'));
	}
}
