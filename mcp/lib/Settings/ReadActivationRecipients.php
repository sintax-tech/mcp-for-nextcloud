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
use OCA\Mcp\Access\Policy\GroupSourceClassifier;
use OCA\Mcp\Access\Policy\OptionalAppDefaultReads;
use OCP\IUserManager;

/** Identifies people for whom a native enablement opens a default MCP read. */
final class ReadActivationRecipients {
	/**
	 * @param GrantPolicy $policy current connected users
	 * @param OptionalAppDefaultReads $reads targeted default reads, independent of other modules
	 * @param IUserManager $users native account lookup
	 * @param GroupSourceClassifier $groups fresh native members by group
	 * @param GuestRestrictions $guests native Guests app access filter
	 */
	public function __construct(
		private GrantPolicy $policy,
		private OptionalAppDefaultReads $reads,
		private IUserManager $users,
		private GroupSourceClassifier $groups,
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
	 * @param list<string>|null $audience current group audience (null when enabled for everyone)
	 * @return list<array{uid:string,name:string,module:string}> affected users and their newly available modules
	 */
	public function affected(string $app, array $before, ?array $audience): array {
		if (!$this->policy->globalEnabled()) {
			return [];
		}
		$uids = array_fill_keys($this->policy->connectedUsers(), true);
		foreach ($before as $gid) {
			$uids = array_diff_key($uids, array_fill_keys($this->groups->members($gid), true));
		}
		if ($audience !== null) {
			$admitted = [];
			foreach (array_diff($audience, $before) as $gid) {
				$admitted += array_fill_keys($this->groups->members($gid), true);
			}
			$uids = array_intersect_key($uids, $admitted);
		}

		$candidates = array_map('strval', array_keys($uids));
		$affected = $names = [];
		foreach (self::modules()[$app] ?? [] as $module) {
			foreach ($this->reads->uids($module, $candidates) as $uid) {
				if (!array_key_exists($uid, $names)) {
					$user = $this->users->get($uid);
					$names[$uid] = $user !== null && $user->isEnabled() && $this->guests->allowsApp($uid, $app)
						? $user->getDisplayName() : null;
				}
				if ($names[$uid] !== null) {
					$affected[] = ['uid' => $uid, 'name' => $names[$uid], 'module' => $module];
				}
			}
		}
		return $affected;
	}
}
