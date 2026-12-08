<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Files\Tools\SetFavorite;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/**
 * files.favorites (1.5.0) is a new grant: denied on a clean installation, still denied after an upgrade for a user and a
 * group that had every earlier Files operation (the old Full level and cross-storage moves included), never written by reading the saved
 * policy, and only an explicit grant of that operation allows it; files.edit never changes a favorite.
 */
final class FavoriteGrantTest extends TestCase {
	/** Files operations available before the favorites operation. */
	private const LEGACY = ['read', 'edit', 'create', 'move', 'restore', 'share', 'link', 'delete', 'tags', 'comments', 'move_across'];

	/**
	 * @return void the operation is the one the personal favorite tool is admitted by, catalogued in the workflow order, and denied by default
	 */
	public function testNewOperationIsCatalogedAndDeniedByDefault(): void {
		self::assertSame('favorites', SetFavorite::definition()->operation);
		self::assertSame(['read', 'edit', 'create', 'move', 'move_across', 'restore', 'delete', 'share', 'link', 'tags', 'comments', 'favorites'], GrantCatalog::CATALOG['files']);
		self::assertTrue(GrantPolicy::inCatalog('files', 'favorites'));
		self::assertFalse(GrantPolicy::defaultGranted('files', 'favorites'));
		$data = new InMemoryConfig();
		self::assertFalse(InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore())->granted('alice', 'files', 'favorites'));
		self::assertSame([], $data->user);
	}

	/**
	 * @return void a user and a group saved with every earlier Files operation keep them all and stay denied for the new
	 *              one, and reading the policy rewrites nothing
	 */
	public function testUpgradeKeepsEveryEarlierFilesOperationWithoutTheNewOne(): void {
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
			self::assertFalse($state[$uid]['grants']['files']['favorites'], $uid);
			self::assertFalse($policy->granted($uid, 'files', 'favorites'), $uid);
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
		$policy->setGrant('alice', 'files', 'favorites', true);
		self::assertTrue($policy->granted('alice', 'files', 'favorites'));
		self::assertFalse($policy->granted('bob', 'files', 'favorites'));
		self::assertTrue($policy->granted('alice', 'files', 'read'), 'the existing read default is preserved');
		self::assertFalse($policy->granted('alice', 'files', 'edit'), 'favorites alone never grants editing Files');
		$policy->setGrant('alice', 'files', 'favorites', false);
		self::assertFalse($policy->granted('alice', 'files', 'favorites'));
	}

	/** @return void choosing Full now includes favorites, while every earlier tier excludes it */
	public function testAdminFullCanExplicitlyGrantFavorites(): void {
		$source = (string)file_get_contents(dirname(__DIR__, 4) . '/src/admin/access/levels/files.js');
		self::assertSame(1, preg_match('/catalog\.tiers\.files = (\[.*\])/', $source, $match));
		$tiers = json_decode(str_replace("'", '"', $match[1]), true, flags: JSON_THROW_ON_ERROR);
		self::assertNotContains('favorites', $tiers[0]);
		self::assertNotContains('favorites', $tiers[1]);
		self::assertContains('favorites', $tiers[3]);
	}
}
