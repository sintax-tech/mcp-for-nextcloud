<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/**
 * files.import_url (1.6.0, UP-65b) is a new grant: denied on a clean installation, still denied after an upgrade for a
 * user and a group saved with every earlier Files operation (the old Full level and the cross-storage level), never
 * written by reading the saved policy, and only an explicit grant allows it; it implies neither create nor edit, and no
 * access level of the admin page grants it.
 */
final class ImportUrlGrantTest extends TestCase {
	/** Files operations before the attachment grant, in the PM-73 matrix order. */
	private const LEGACY = ['read', 'edit', 'create', 'move', 'move_across', 'restore', 'delete', 'share', 'link', 'tags', 'comments', 'favorites', 'office_edit'];

	/** @return void the operation is appended last and denied by default */
	public function testNewOperationIsCatalogedAndDeniedByDefault(): void {
		self::assertSame([...self::LEGACY, 'import_url'], GrantCatalog::CATALOG['files']);
		self::assertTrue(GrantPolicy::inCatalog('files', 'import_url'));
		self::assertFalse(GrantPolicy::defaultGranted('files', 'import_url'));
		$data = new InMemoryConfig();
		self::assertFalse(InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore())->granted('alice', 'files', 'import_url'));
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
			self::assertFalse($state[$uid]['grants']['files']['import_url'], $uid);
			self::assertFalse($policy->granted($uid, 'files', 'import_url'), $uid);
		}
		self::assertSame($saved, [$data->user, $data->app, $data->revision, $data->authEpoch]);
		self::assertSame($rows, $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation'));
	}

	/** @return void an explicit grant allows that user only and implies no other operation */
	public function testOnlyAnExplicitGrantAllowsIt(): void {
		$policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		$policy->setGrant('alice', 'files', 'import_url', true);
		self::assertTrue($policy->granted('alice', 'files', 'import_url'));
		self::assertFalse($policy->granted('bob', 'files', 'import_url'));
		self::assertFalse($policy->granted('alice', 'files', 'edit'), 'files.import_url alone never edits files');
		self::assertFalse($policy->granted('alice', 'files', 'create'), 'files.import_url alone never creates files');
		$policy->setGrant('alice', 'files', 'import_url', false);
		self::assertFalse($policy->granted('alice', 'files', 'import_url'));
	}

	/** @return void the admin page keeps it out of every level and lists it as the opt-in operation of Files */
	public function testAdminLevelsNeverGrantIt(): void {
		$source = (string)file_get_contents(dirname(__DIR__, 5) . '/src/admin/access/levels/files.js');
		self::assertSame(1, preg_match('/catalog\.tiers\.files = (\[.*\])/', $source, $match));
		$tiers = json_decode(str_replace("'", '"', $match[1]), true, flags: JSON_THROW_ON_ERROR);
		self::assertNotContains('import_url', array_merge(...$tiers));
		self::assertSame(1, preg_match('/catalog\.manualOperations = \{ \.\.\.catalog\.manualOperations, files: (\[[^\]]*\]) \}/', $source, $manual));
		self::assertSame(['import_url'], json_decode(str_replace("'", '"', $manual[1]), true, flags: JSON_THROW_ON_ERROR));
	}
}
