<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/**
 * files.move_across (1.5.0) is a new grant: denied on a clean installation, still denied after an upgrade for a user
 * and a group that had every earlier Files operation (the old Full level included), never written by reading the
 * saved policy, and only an explicit grant of that operation allows it.
 */
final class CrossStorageGrantTest extends TestCase {
	/** Files operations published before 1.5.0, the old Full level included. */
	private const LEGACY = ['read', 'edit', 'create', 'move', 'restore', 'share', 'link', 'delete', 'tags', 'comments'];

	/**
	 * @return void the operation is the one cross-storage admission checks, appended last, and denied by default
	 */
	public function testNewOperationIsCatalogedAndDeniedByDefault(): void {
		self::assertEqualsCanonicalizing([...self::LEGACY, 'move_across', 'favorites', 'office_edit'], GrantCatalog::CATALOG['files']);
		self::assertTrue(GrantPolicy::inCatalog('files', 'move_across'));
		self::assertFalse(GrantPolicy::defaultGranted('files', 'move_across'));
		$data = new InMemoryConfig();
		self::assertFalse(InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore())->granted('alice', 'files', 'move_across'));
		self::assertSame([], $data->user);
	}

	/**
	 * @return void a user and a group saved with every earlier Files operation keep them all and stay denied for the
	 *              new one, and reading the policy rewrites nothing
	 */
	public function testUpgradeKeepsTheOldFullLevelWithoutTheNewOperation(): void {
		$data = new InMemoryConfig();
		$data->groupBackends = [new ArrayGroupBackend(static fn (): array => ['team' => ['bob']])];
		$config = $data->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		foreach (self::LEGACY as $operation) {
			$policy->setGrant('alice', 'files', $operation, true);
		}
		InMemoryConfig::groupPolicy($config, 'team', ['files' => self::LEGACY]);
		$db = InMemoryConfig::groupDatabase($config)->dbal;
		$rows = $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation');
		$saved = [$data->user, $data->app, $data->revision, $data->authEpoch];
		$state = $policy->forUsers(['alice', 'bob']);
		foreach (['alice', 'bob'] as $uid) {
			foreach (self::LEGACY as $operation) {
				self::assertTrue($policy->granted($uid, 'files', $operation), $uid . ' ' . $operation);
			}
			self::assertFalse($state[$uid]['grants']['files']['move_across'], $uid);
			self::assertFalse($policy->granted($uid, 'files', 'move_across'), $uid);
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
		$policy->setGrant('alice', 'files', 'move_across', true);
		self::assertTrue($policy->granted('alice', 'files', 'move_across'));
		self::assertFalse($policy->granted('bob', 'files', 'move_across'));
		self::assertFalse($policy->granted('alice', 'files', 'move'), 'files.move_across alone never grants move');
		$policy->setGrant('alice', 'files', 'move_across', false);
		self::assertFalse($policy->granted('alice', 'files', 'move_across'));
	}

	/**
	 * @return void the admin page offers a separate opt-in after Edit and excludes cross-storage moves from Full
	 */
	public function testAdminLevelsKeepFullDeniedAndOfferAnExplicitLevel(): void {
		$source = (string)file_get_contents(dirname(__DIR__, 4) . '/src/admin/access/levels/files.js');
		self::assertSame(1, preg_match('/catalog\.tiers\.files = (\[.*\])/', $source, $match));
		$tiers = json_decode(str_replace("'", '"', $match[1]), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['read'], $tiers[0]);
		self::assertNotContains('move_across', $tiers[1]);
		self::assertSame(['move_across'], $tiers[2]);
		self::assertNotContains('move_across', $tiers[3]);
		self::assertStringContainsString("catalog.tierExclusions.files = { full: ['move_across'] }", $source);
	}
}
