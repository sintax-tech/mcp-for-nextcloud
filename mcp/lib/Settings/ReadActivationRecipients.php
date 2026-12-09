<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings;

use OCA\Mcp\Access\Grants\GrantMatrix;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\PolicyResolver;
use OCP\IGroupManager;
use OCP\IUserManager;

/** Identifies people for whom a native enablement opens a default MCP read. */
final class ReadActivationRecipients {
	/**
	 * @param GrantPolicy $policy current connected users
	 * @param PolicyResolver $resolver read-only effective policy snapshots
	 * @param IUserManager $users native account lookup
	 * @param IGroupManager $groups native app audience membership
	 * @param GuestRestrictions $guests native Guests app access filter
	 */
	public function __construct(
		private GrantPolicy $policy,
		private PolicyResolver $resolver,
		private IUserManager $users,
		private IGroupManager $groups,
		private GuestRestrictions $guests,
	) {}

	/** @return array<string,list<string>> module IDs with a default read, keyed by the optional app that enables them */
	public static function modules(): array {
		$modules = [];
		foreach (GrantMatrix::MODULE_APPS as $module => $app) {
			if ($app !== '' && $app !== 'files' && GrantPolicy::inCatalog($module, 'read') && GrantPolicy::defaultGranted($module, 'read')) {
				$modules[$app][] = $module;
			}
		}
		return $modules;
	}

	/**
	 * @param string $app app whose audience expanded
	 * @param list<string> $before former group audience (empty when unavailable)
	 * @return list<array{uid:string,name:string,module:string}> affected users and their newly available modules
	 */
	public function affected(string $app, array $before): array {
		$modules = self::modules()[$app] ?? [];
		$names = [];
		foreach ($this->policy->connectedUsers() as $uid) {
			$user = $this->users->get($uid);
			if ($user === null || !$user->isEnabled() || !$this->guests->allowsApp($uid, $app)
				|| ($before !== [] && array_intersect($before, $this->groups->getUserGroupIds($user)) !== [])) {
				continue;
			}
			$names[$uid] = $user->getDisplayName();
		}
		$affected = [];
		foreach (array_chunk(array_keys($names), GrantMatrix::PAGE_SIZE) as $batch) {
			$contexts = $this->resolver->beginMany($batch, false);
			try {
				foreach ($contexts as $uid => $context) {
					foreach ($modules as $module) {
						$read = $context->resolveEffective($module, 'read');
						if ($read->allowed === true && $read->grantResolution->source === 'default' && $read->scopeResolution->count() !== 0) {
							$affected[] = ['uid' => (string)$uid, 'name' => $names[$uid], 'module' => $module];
						}
					}
				}
			} finally {
				foreach ($contexts as $context) {
					$context->close();
				}
			}
		}
		return $affected;
	}
}
