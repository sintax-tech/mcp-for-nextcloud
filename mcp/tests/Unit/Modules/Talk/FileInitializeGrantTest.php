<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Talk\Tools\InitializeFileConversation;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/**
 * talk.file.initialize (1.5.0) is a new grant: denied on a clean installation, still denied after an upgrade for a
 * user and a group that had every earlier Talk operation (create included, the old Full level), never written by
 * reading the saved policy, and only an explicit grant of that operation allows it; it implies no other operation.
 */
final class FileInitializeGrantTest extends TestCase {
	/** Talk operations published before 1.5.0. */
	private const LEGACY = ['read', 'reply', 'attach', 'quote', 'create'];

	/** @return void the operation is the one the tool is admitted by, appended last, and denied by default */
	public function testNewOperationIsCatalogedAndDeniedByDefault(): void {
		self::assertSame('file.initialize', InitializeFileConversation::definition()->operation);
		self::assertSame([...self::LEGACY, 'file.initialize'], GrantCatalog::CATALOG['talk']);
		self::assertTrue(GrantPolicy::inCatalog('talk', 'file.initialize'));
		self::assertFalse(GrantPolicy::defaultGranted('talk', 'file.initialize'));
		$data = new InMemoryConfig();
		self::assertFalse(InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore())->granted('alice', 'talk', 'file.initialize'));
		self::assertSame([], $data->user);
	}

	/**
	 * @return void a user and a group saved with every earlier Talk operation keep them all and stay denied for the new
	 *              one, and reading the policy rewrites nothing
	 */
	public function testUpgradeKeepsEveryEarlierTalkOperationWithoutTheNewOne(): void {
		$data = new InMemoryConfig();
		$data->groupBackends = [new ArrayGroupBackend(static fn (): array => ['team' => ['bob']])];
		$config = $data->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		foreach (self::LEGACY as $operation) {
			$policy->setGrant('alice', 'talk', $operation, true);
		}
		InMemoryConfig::groupPolicy($config, 'team', ['talk' => self::LEGACY]);
		$db = InMemoryConfig::groupDatabase($config)->dbal;
		$rows = $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation');
		$saved = [$data->user, $data->app, $data->revision, $data->authEpoch];
		$state = $policy->forUsers(['alice', 'bob']);
		foreach (['alice', 'bob'] as $uid) {
			foreach (self::LEGACY as $operation) {
				self::assertTrue($policy->granted($uid, 'talk', $operation), $uid . ' ' . $operation);
			}
			self::assertFalse($state[$uid]['grants']['talk']['file.initialize'], $uid);
			self::assertFalse($policy->granted($uid, 'talk', 'file.initialize'), $uid);
		}
		self::assertSame($saved, [$data->user, $data->app, $data->revision, $data->authEpoch]);
		self::assertSame($rows, $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation'));
	}

	/** @return void an explicit grant allows that user only, implies no other operation, and revoking it denies again */
	public function testOnlyAnExplicitGrantAllowsIt(): void {
		$data = new InMemoryConfig();
		$policy = InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore());
		$policy->setGrant('alice', 'talk', 'file.initialize', true);
		self::assertTrue($policy->granted('alice', 'talk', 'file.initialize'));
		self::assertFalse($policy->granted('bob', 'talk', 'file.initialize'));
		self::assertFalse($policy->granted('alice', 'talk', 'create'), 'talk.file.initialize alone never opens other conversations');
		self::assertFalse($policy->granted('alice', 'talk', 'reply'), 'talk.file.initialize alone never posts in conversations');
		$policy->setGrant('alice', 'talk', 'file.initialize', false);
		self::assertFalse($policy->granted('alice', 'talk', 'file.initialize'));
	}

	/** @return void the admin page offers it only in the Full level of Talk, chosen again after the upgrade */
	public function testAdminLevelsOfferItOnlyInFull(): void {
		$source = (string)file_get_contents(dirname(__DIR__, 4) . '/src/admin/access/levels/talk.js');
		self::assertSame(1, preg_match('/catalog\.tiers\.talk = (\[.*\])/', $source, $match));
		$tiers = json_decode(str_replace("'", '"', $match[1]), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['create', 'file.initialize'], $tiers[array_key_last($tiers)]);
		self::assertSame([], array_values(array_filter(array_slice($tiers, 0, -1), static fn (array $tier): bool => in_array('file.initialize', $tier, true))));
	}
}
