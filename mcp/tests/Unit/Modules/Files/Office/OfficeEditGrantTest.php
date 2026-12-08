<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/**
 * files.office_edit (1.6.0, OF-0) is a new grant: denied on a clean installation, still denied after an upgrade for a
 * user and a group saved with every earlier Files operation (the old Full level), never written by reading the saved
 * policy, and only an explicit grant allows it; it implies no other operation. No tool uses it yet.
 */
final class OfficeEditGrantTest extends TestCase {
	/** Files operations published before 1.6.0. */
	private const LEGACY = ['read', 'edit', 'create', 'move', 'restore', 'share', 'link', 'delete', 'tags', 'comments', 'move_across', 'favorites'];

	/** @return void the operation is appended last and denied by default */
	public function testNewOperationIsCatalogedAndDeniedByDefault(): void {
		self::assertSame([...self::LEGACY, 'office_edit'], GrantCatalog::CATALOG['files']);
		self::assertTrue(GrantPolicy::inCatalog('files', 'office_edit'));
		self::assertFalse(GrantPolicy::defaultGranted('files', 'office_edit'));
		$data = new InMemoryConfig();
		self::assertFalse(InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore())->granted('alice', 'files', 'office_edit'));
		self::assertSame([], $data->user);
	}

	/** @return void a user and a group saved with every earlier Files operation stay denied, and reading writes nothing */
	public function testUpgradeKeepsEveryEarlierOperationWithoutTheNewOne(): void {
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
			self::assertFalse($state[$uid]['grants']['files']['office_edit'], $uid);
			self::assertFalse($policy->granted($uid, 'files', 'office_edit'), $uid);
		}
		self::assertSame($saved, [$data->user, $data->app, $data->revision, $data->authEpoch]);
		self::assertSame($rows, $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation'));
	}

	/** @return void an explicit grant allows that user only and implies no other operation */
	public function testOnlyAnExplicitGrantAllowsIt(): void {
		$policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		$policy->setGrant('alice', 'files', 'office_edit', true);
		self::assertTrue($policy->granted('alice', 'files', 'office_edit'));
		self::assertFalse($policy->granted('bob', 'files', 'office_edit'));
		self::assertFalse($policy->granted('alice', 'files', 'edit'), 'files.office_edit alone never edits files');
		$policy->setGrant('alice', 'files', 'office_edit', false);
		self::assertFalse($policy->granted('alice', 'files', 'office_edit'));
	}

	/** @return void the admin page offers it only in the Full level of Files, as a row of the current matrix */
	public function testAdminLevelsOfferItOnlyInFull(): void {
		$source = (string)file_get_contents(dirname(__DIR__, 5) . '/src/admin/access/levels/files.js');
		self::assertSame(1, preg_match('/catalog\.tiers\.files = (\[.*\])/', $source, $match));
		$tiers = json_decode(str_replace("'", '"', $match[1]), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame([], array_values(array_filter([$tiers[0], $tiers[1], $tiers[3]], static fn (array $tier): bool => in_array('office_edit', $tier, true))));
		self::assertContains('office_edit', $tiers[2]);
	}
}
