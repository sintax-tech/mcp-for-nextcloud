<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Compat;

use OCA\Mcp\Access\Policy\GroupGrantsService;
use OCA\Mcp\Db\PolicyStateMapper;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use RuntimeException;

/** Seeds the released 1.5.0 app before the native updater installs the Calendar fold. */
final class CalendarFoldUpgradeFixture {
	public const GROUP = 'mcp-it-calendar-fold-group';
	public const BASE_WRITES = 'mcp-it-calendar-fold-writes';
	public const DENIES_RECURRENCE = 'mcp-it-calendar-fold-no-series';
	public const DENIES_SUBSCRIPTIONS = 'mcp-it-calendar-fold-deny';
	public const OLD_ONLY = 'mcp-it-calendar-fold-old';
	public const INHERITS_DEFAULT = 'mcp-it-calendar-fold-default';

	public const OLD_OPERATIONS = ['recurrence', 'subscriptions', 'occurrence.edit', 'occurrence.delete', 'series.split'];
	public const BASE_OPERATIONS = ['read', 'create', 'edit', 'move', 'delete'];

	/** @return array<string, mixed> The grant values and effective answers recorded before the upgrade. */
	public static function seed(string $version): array {
		$users = Server::get(IUserManager::class);
		$policy = Server::get(LegacyPolicyName::get($version));
		$group = Server::get(IGroupManager::class)->createGroup(self::GROUP) ?? throw new RuntimeException('Cannot seed the Calendar group');
		$configured = [
			self::BASE_WRITES => ['read' => true, 'create' => true, 'edit' => true, 'delete' => true],
			self::DENIES_RECURRENCE => ['create' => true, 'edit' => true, 'delete' => true, 'recurrence' => false],
			self::DENIES_SUBSCRIPTIONS => ['subscriptions' => false],
			self::OLD_ONLY => ['subscriptions' => true, 'recurrence' => true, 'occurrence.edit' => true, 'occurrence.delete' => true, 'series.split' => true],
			self::INHERITS_DEFAULT => [],
		];
		foreach ($configured as $uid => $grants) {
			$user = $users->createUser($uid, bin2hex(random_bytes(24)));
			if ($user === false) {
				throw new RuntimeException('Cannot seed the Calendar account ' . $uid);
			}
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
			if ($uid === self::DENIES_SUBSCRIPTIONS) {
				$group->addUser($user);
			}
			foreach ($grants as $operation => $allowed) {
				$policy->setGrant($uid, 'calendar', $operation, $allowed);
			}
		}
		$service = Server::get(GroupGrantsService::class);
		$revision = Server::get(PolicyStateMapper::class)->state()['revision'];
		$groupGrants = ['calendar' => ['read', 'move', 'delete', 'subscriptions', 'occurrence.delete']];
		$preview = $service->preview($revision, ReleaseUpgradeProbe::UID, self::GROUP, $groupGrants);
		$service->save($preview['revision'], ReleaseUpgradeProbe::UID, self::GROUP, $preview['grants'], $preview['previewId']);

		$effective = [];
		foreach (array_keys($configured) as $uid) {
			foreach ([...self::BASE_OPERATIONS, ...self::OLD_OPERATIONS] as $operation) {
				$effective[$uid][$operation] = $policy->granted($uid, 'calendar', $operation);
			}
		}
		return ['configured' => $configured, 'group' => $groupGrants, 'effective' => $effective];
	}
}
