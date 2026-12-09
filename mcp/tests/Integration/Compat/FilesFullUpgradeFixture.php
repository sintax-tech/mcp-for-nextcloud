<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Compat;

use OCA\Mcp\Access\Policy\GroupGrantsService;
use OCA\Mcp\Db\PolicyStateMapper;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use RuntimeException;

/** Saves individual and group policies through the released 1.5.0 app before the native upgrader runs. */
final class FilesFullUpgradeFixture {
	public const FULL = 'mcp-it-files-fold-full';
	public const CROSS = 'mcp-it-files-fold-cross';
	public const RC = 'mcp-it-files-fold-rc';
	public const MEMBER = 'mcp-it-files-fold-member';
	public const DENY = 'mcp-it-files-fold-deny';
	public const DEFAULT = 'mcp-it-files-fold-default';
	public const GROUP = 'mcp-it-files-fold-group';
	public const CROSS_GROUP = 'mcp-it-files-fold-cross-group';
	public const OLD_FULL = ['read', 'edit', 'create', 'move', 'restore', 'delete', 'share', 'link', 'tags', 'comments', 'favorites'];

	/** @param string $version Installed baseline. @return array<string, mixed> Snapshot taken on 1.5.0. */
	public static function seed(string $version): array {
		$users = Server::get(IUserManager::class);
		$groups = Server::get(IGroupManager::class);
		$policy = Server::get(LegacyPolicyName::get($version));
		$config = Server::get(IConfig::class);
		$group = $groups->createGroup(self::GROUP) ?? throw new RuntimeException('Cannot seed the Files Full group');
		$crossGroup = $groups->createGroup(self::CROSS_GROUP) ?? throw new RuntimeException('Cannot seed the Files cross-storage group');
		$full = array_fill_keys(self::OLD_FULL, true);
		$policies = [self::FULL => $full, self::CROSS => $full + ['move_across' => true], self::RC => $full,
			self::MEMBER => [], self::DENY => ['move_across' => false], self::DEFAULT => []];
		foreach ($policies as $uid => $grants) {
			$user = $users->createUser($uid, bin2hex(random_bytes(24)));
			if ($user === false) {
				throw new RuntimeException('Cannot seed the Files account ' . $uid);
			}
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
			foreach ($grants as $operation => $allowed) {
				$policy->setGrant($uid, 'files', $operation, $allowed);
			}
			if ($uid === self::MEMBER || $uid === self::DENY) {
				$group->addUser($user);
			}
			if ($uid === self::DENY) {
				$crossGroup->addUser($user);
			}
		}
		// 1.5.0 has no import_url operation. Seed the exact stored value a 1.6.0-rc.1 admin would have saved.
		$config->setUserValue(self::RC, 'mcp', 'grant_files_import_url', '1');
		$service = Server::get(GroupGrantsService::class);
		foreach ([self::GROUP => self::OLD_FULL, self::CROSS_GROUP => ['move_across']] as $gid => $grants) {
			$revision = Server::get(PolicyStateMapper::class)->state()['revision'];
			$preview = $service->preview($revision, ReleaseUpgradeProbe::UID, $gid, ['files' => $grants]);
			$service->save($preview['revision'], ReleaseUpgradeProbe::UID, $gid, $preview['grants'], $preview['previewId']);
		}
		$before = [];
		foreach (array_keys($policies) as $uid) {
			foreach ([...self::OLD_FULL, 'move_across'] as $operation) {
				$before[$uid]['effective'][$operation] = $policy->granted($uid, 'files', $operation);
			}
			foreach (['import_url', 'move_across'] as $operation) {
				$before[$uid]['stored'][$operation] = $config->getUserValue($uid, 'mcp', 'grant_files_' . $operation, 'absent');
			}
		}
		return $before;
	}
}
