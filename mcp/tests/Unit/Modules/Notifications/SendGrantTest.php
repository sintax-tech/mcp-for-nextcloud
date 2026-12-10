<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Notifications\Tools\SendNotification;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/**
 * notifications.send (1.6.0) is a new grant: denied on a clean installation, still denied after an upgrade for a user
 * and a group saved with every earlier Notifications operation (the old Full level), never written by reading the
 * saved policy, and only an explicit grant of that operation allows it; it implies no other operation.
 */
final class SendGrantTest extends TestCase {
	/** Notifications operations published before 1.6.0. */
	private const LEGACY = ['read', 'dismiss'];

	/** @return void the operation is the one the tool is admitted by, appended last, and denied by default */
	public function testNewOperationIsCatalogedAndDeniedByDefault(): void {
		self::assertSame('send', SendNotification::definition()->operation);
		self::assertSame([...self::LEGACY, 'send'], GrantCatalog::CATALOG['notifications']);
		self::assertTrue(GrantPolicy::inCatalog('notifications', 'send'));
		self::assertFalse(GrantPolicy::defaultGranted('notifications', 'send'));
		$data = new InMemoryConfig();
		self::assertFalse(InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore())->granted('alice', 'notifications', 'send'));
		self::assertSame([], $data->user);
	}

	/**
	 * @return void a user and a group saved with every earlier Notifications operation keep them all and stay denied for
	 *              the new one, and reading the policy rewrites nothing
	 */
	public function testUpgradeKeepsEveryEarlierOperationWithoutTheNewOne(): void {
		$data = new InMemoryConfig();
		$data->groupBackends = [new ArrayGroupBackend(static fn (): array => ['team' => ['bob']])];
		$config = $data->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		foreach (self::LEGACY as $operation) {
			$policy->setGrant('alice', 'notifications', $operation, true);
		}
		InMemoryConfig::groupPolicy($config, 'team', ['notifications' => self::LEGACY]);
		$db = InMemoryConfig::groupDatabase($config)->dbal;
		$rows = $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation');
		$saved = [$data->user, $data->app, $data->revision, $data->authEpoch];
		$state = $policy->forUsers(['alice', 'bob']);
		foreach (['alice', 'bob'] as $uid) {
			foreach (self::LEGACY as $operation) {
				self::assertTrue($policy->granted($uid, 'notifications', $operation), $uid . ' ' . $operation);
			}
			self::assertFalse($state[$uid]['grants']['notifications']['send'], $uid);
			self::assertFalse($policy->granted($uid, 'notifications', 'send'), $uid);
		}
		self::assertSame($saved, [$data->user, $data->app, $data->revision, $data->authEpoch]);
		self::assertSame($rows, $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation'));
	}

	/** @return void an explicit grant allows that user only, implies no other operation, and revoking it denies again */
	public function testOnlyAnExplicitGrantAllowsIt(): void {
		$data = new InMemoryConfig();
		$policy = InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore());
		$policy->setGrant('alice', 'notifications', 'send', true);
		self::assertTrue($policy->granted('alice', 'notifications', 'send'));
		self::assertFalse($policy->granted('bob', 'notifications', 'send'));
		self::assertFalse($policy->granted('alice', 'notifications', 'dismiss'), 'notifications.send alone never dismisses');
		self::assertFalse($policy->granted('alice', 'notifications', 'read'), 'notifications.send alone never reads the inbox');
		$policy->setGrant('alice', 'notifications', 'send', false);
		self::assertFalse($policy->granted('alice', 'notifications', 'send'));
	}

	/** @return void the admin page offers it only in the Full level of Notifications, chosen again after the upgrade */
	public function testAdminLevelsOfferItOnlyInFull(): void {
		$source = (string)file_get_contents(dirname(__DIR__, 4) . '/src/admin/access/levels/notifications.js');
		self::assertSame(1, preg_match('/catalog\.tiers\.notifications = (\[.*\])/', $source, $match));
		$tiers = json_decode(str_replace("'", '"', $match[1]), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['dismiss', 'send'], $tiers[array_key_last($tiers)]);
		self::assertSame([], array_values(array_filter(array_slice($tiers, 0, -1), static fn (array $tier): bool => in_array('send', $tier, true))));
	}
}
