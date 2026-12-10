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

/** Seeds Deck policies through the installed MCP 1.6.0 before the native Nextcloud upgrade. */
final class DeckCommentsUpgradeFixture {
	public const FULL = 'mcp-it-deck-fold-full';
	public const MEMBER = 'mcp-it-deck-fold-member';
	public const GROUP = 'mcp-it-deck-fold-group';
	public const OLD_FULL = ['read', 'create', 'edit', 'move', 'delete', 'labels'];

	/** @return array<string,array<string,string>> Pre-upgrade raw values of the future operations. */
	public static function seed(): array {
		$policy = Server::get(LegacyPolicyName::get('1.6.0'));
		$config = Server::get(IConfig::class);
		$users = Server::get(IUserManager::class);
		$group = Server::get(IGroupManager::class)->createGroup(self::GROUP) ?? throw new RuntimeException('Cannot seed Deck group');
		$before = [];
		foreach ([self::FULL, self::MEMBER] as $uid) {
			$user = $users->createUser($uid, bin2hex(random_bytes(24))) ?: throw new RuntimeException('Cannot seed Deck user');
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
			if ($uid === self::FULL) {
				foreach (self::OLD_FULL as $operation) {
					$policy->setGrant($uid, 'deck', $operation, true);
				}
			} else {
				$group->addUser($user);
			}
			foreach (['comments.read', 'comments.write'] as $operation) {
				$before[$uid][$operation] = $config->getUserValue($uid, 'mcp', 'grant_deck_' . $operation, 'absent');
			}
		}
		$service = Server::get(GroupGrantsService::class);
		$revision = Server::get(PolicyStateMapper::class)->state()['revision'];
		$preview = $service->preview($revision, ReleaseUpgradeProbe::UID, self::GROUP, ['deck' => self::OLD_FULL]);
		$service->save($preview['revision'], ReleaseUpgradeProbe::UID, self::GROUP, $preview['grants'], $preview['previewId']);
		return $before;
	}
}
