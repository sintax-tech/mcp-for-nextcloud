<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Policy;

use OCA\Mcp\Db\GroupGrantsMapper;
use OCA\Mcp\Db\GroupLifeMapper;
use OCA\Mcp\Db\IdentityKey;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Db\ResourceScopeMapper;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCA\Mcp\Access\Grants\GrantMatrix;
use OCA\Mcp\Access\Grants\ModuleDenial;
use OCA\Mcp\Access\Grants\NewsAvailability;
use OCA\Mcp\Access\Grants\ActivityAvailability;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Access\ResourceScope\ScopeGuard;
use OCA\Mcp\Access\ResourceScope\Groups\GroupScopeReader;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;
use Throwable;

/**
 * The resolution every consumer reads through GrantPolicy: whole-module denial, individual operation overrides,
 * trusted active groups that grant, then the default.
 *
 * Fresh reads clear only the official IUserConfig and IAppConfig caches. Declared limits, deliberately not
 * cleared (§4.2): Database::groupExists keeps a positive cache and getBackends() reflects the backends registered
 * in this process; AppManager keeps its own enabled/installed apps cache, so AppEnablement may miss an app
 * enabled or disabled elsewhere; IUserManager::get returns memoized IUser objects. HTTP and cron processes are
 * short; a long-running worker or occ process can observe these stale values.
 */
class PolicyResolver {
	public function __construct(
		private PolicyStateMapper $state,
		private PolicyWriter $writer,
		private IConfig $config,
		private IUserConfig $userConfig,
		private IAppConfig $appConfig,
		private IUserManager $users,
		private MembershipReader $membership,
		private GroupSourceClassifier $classifier,
		private GroupGrantsMapper $grants,
		private GroupLifeMapper $life,
		private GroupTrustObserver $trust,
		private IAppManager $apps,
		private LogsRoleReader $logs,
		private ResourceScopeMapper $scopes,
		private GroupScopeReader $groupScopes,
		private NewsAvailability $news,
		private ActivityAvailability $activity,
		private ?GrantFoldGate $foldGate = null,
	) {}

	/**
	 * A bounded snapshot assembly: one repeat on concurrent revision change. No directory I/O under a mutex.
	 * @param list<string> $added delivered event overlay
	 * @param list<string> $removed delivered event overlay
	 * @param bool $observe whether an observed loss of group trust is persisted (needs_confirm) by a writer command;
	 *     false where no command may run: a pre-event handler, which never takes the mutex, and the external phase of
	 *     a writer command. The group then simply does not grant in this read.
	 * @throws PolicyUnavailable read failure, unusable writer, or repeated concurrent change; never falls back
	 */
	public function begin(string $uid, array $added = [], array $removed = [], bool $observe = true): PolicyOperationContext {
		return $this->assemble([$uid], [$uid => [$added, $removed]], $observe)[$uid];
	}

	/**
	 * One context per user over a single revision snapshot, for a page of the admin matrix: each policy key is read
	 * once for every user, and the grant rows, lifecycles and classification once per group of the page. The
	 * resolution of each context is the one begin() gives for that user. Close every context.
	 *
	 * @param list<string> $uids Nextcloud user ids
	 * @param bool $observe whether to persist a newly observed loss of group trust
	 * @return array<string, PolicyOperationContext> by uid
	 * @throws PolicyUnavailable read failure, unusable writer, or repeated concurrent change; never falls back
	 */
	public function beginMany(array $uids, bool $observe = true): array {
		$uids = array_values(array_unique(array_map('strval', $uids)));
		return $uids === [] ? [] : $this->assemble($uids, [], $observe);
	}

	/**
	 * Grant-only contexts: admin counting only, not an access decision. Used in a caller-bounded batch. These contexts support eligible,
	 * granted and inherited only: no effective gates/resource scope are assembled, and no trust observation writes.
	 * Group rows and raw overrides are fetched in batches, rather than once per member. Close every context.
	 *
	 * @param list<string> $uids
	 * @return array<string, PolicyOperationContext>
	 */
	public function beginManyGrants(array $uids): array {
		$uids = array_values(array_unique(array_map('strval', $uids)));
		return $uids === [] ? [] : $this->assemble($uids, [], false, true);
	}

	/**
	 * Every user whose eligibility resolves to true now, for the admin filters and totals (contracts §4.3, T10): the
	 * individual Allows ('1') and the members of each group that may grant eligibility (trusted, active lifecycle),
	 * less every member with an individual value other than '1' (a Deny, or an invalid value, which denies). A user
	 * who would be eligible only through a group of indeterminate policy is not counted, since unknown is not
	 * eligible, and the aggregation of other backends never adds anyone. A user in two groups counts once.
	 *
	 * Members come from the backend that serves each group (one call per group), never from a cached IGroup.
	 *
	 * @return list<string> uids, unique, sorted bytewise
	 * @throws PolicyUnavailable when a group or a value cannot be read, or the policy keeps changing
	 */
	public function eligibleUids(): array {
		try {
			for ($attempt = 0; $attempt < 2; ++$attempt) {
				$this->writer->assertUsable();
				$this->appConfig->clearCache(false);
				$before = $this->state->state();
				$eligible = [];
				foreach ($this->userConfig->searchUsersByValueString(GrantPolicy::APP, GrantPolicy::ELIGIBLE_KEY, '1') as $uid) {
					$eligible[(string)$uid] = true;
				}
				$gids = $this->grants->groupsGranting('_system', 'eligible');
				$lifecycles = [];
				foreach ($this->life->forGroups($gids) as $row) {
					$lifecycles[IdentityKey::group($row['groupId'])] = $row;
				}
				$members = $lost = [];
				foreach ($gids as $gid) {
					$life = $lifecycles[IdentityKey::group($gid)] ?? null;
					$trusted = $this->classifier->trusted($gid);
					if (!$trusted && ($life['state'] ?? null) === GroupLifeMapper::ACTIVE) {
						$lost[] = ['groupId' => $gid, 'gen' => $life['gen']];
					}
					if (!$trusted || ($life['state'] ?? null) !== GroupLifeMapper::ACTIVE) {
						continue;
					}
					foreach ($this->classifier->members($gid) as $uid) {
						if (!isset($eligible[$uid])) {
							$members[$uid] = true;
						}
					}
				}
				$this->trust->observe($lost);
				foreach (array_chunk(array_map('strval', array_keys($members)), 500) as $chunk) {
					// Any individual value but '1' wins over the group: a Deny, or an invalid value.
					foreach ($this->config->getUserValueForUsers(GrantPolicy::APP, GrantPolicy::ELIGIBLE_KEY, $chunk) as $uid => $value) {
						unset($members[$uid]);
					}
				}
				$uids = array_map('strval', [...array_keys($eligible), ...array_keys($members)]);
				$uids = array_values(array_unique($uids));
				sort($uids, SORT_STRING);
				$after = $this->state->state();
				$this->writer->assertUsable();
				if ($before['revision'] === $after['revision']) {
					return $uids;
				}
			}
			throw new PolicyUnavailable('Policy changed while listing eligible users');
		} catch (Throwable $e) {
			if ($e instanceof PolicyUnavailable) {
				throw $e;
			}
			throw new PolicyUnavailable('Cannot list eligible users', previous: $e);
		}
	}

	/**
	 * @param list<string> $uids
	 * @param array<string, array{0:list<string>, 1:list<string>}> $overlays added and removed GIDs by uid
	 * @return array<string, PolicyOperationContext> by uid
	 * @throws PolicyUnavailable
	 */
	private function assemble(array $uids, array $overlays, bool $observe, bool $grantsOnly = false): array {
		try {
			for ($attempt = 0; $attempt < 2; ++$attempt) {
				$this->writer->assertUsable();
				foreach ($uids as $uid) {
					$this->userConfig->clearCache($uid, false);
				}
				$this->appConfig->clearCache(false);
				$before = $this->state->state();
				$users = $ids = $all = [];
				foreach ($uids as $uid) {
					$user = $users[$uid] = $this->users->get($uid);
					[$added, $removed] = $overlays[$uid] ?? [[], []];
					$ids[$uid] = $user === null ? [] : $this->membership->read($user, true, $added, $removed);
					foreach ($ids[$uid] as $gid) {
						$all[IdentityKey::group($gid)] = $gid;
					}
				}
				$all = array_values($all);
				$lifecycles = $groups = $lost = [];
				foreach ($this->life->forGroups($all) as $row) {
					$lifecycles[IdentityKey::group($row['groupId'])] = $row;
				}
				foreach ($this->grants->forGroups($all) as $row) {
					if ($row['grants'] === []) {
						continue;
					}
					$key = IdentityKey::group($row['groupId']);
					$life = $lifecycles[$key] ?? null;
					$trusted = $this->classifier->trusted($row['groupId']);
					// The gen lets a writer command compare, under its mutex, the lifecycle this read relied on.
					$groups[$key] = $row + ['trusted' => $trusted, 'state' => $life['state'] ?? null, 'gen' => $life['gen'] ?? null];
					if (!$trusted && ($life['state'] ?? null) === GroupLifeMapper::ACTIVE) {
						$lost[] = ['groupId' => $row['groupId'], 'gen' => $life['gen']];
					}
				}
				if ($observe) {
					$this->trust->observe($lost);
				}
				$raw = [];
				foreach (self::keys() as $key) {
					$values = $this->config->getUserValueForUsers(GrantPolicy::APP, $key, $uids);
					foreach ($uids as $uid) {
						$raw[$uid][$key] = array_key_exists($uid, $values)
							? ['present' => true, 'value' => $values[$uid]] : ['present' => false];
					}
				}
				$service = $this->config->getAppValue(GrantPolicy::APP, GrantPolicy::SERVICE_KEY, '0') === '1';
				$blocked = ($this->foldGate ??= new GrantFoldGate($this->config))->blocked();
				$capabilityReasons = $grantsOnly ? [] : $this->capabilityReasons();
				$parts = [];
				foreach ($uids as $uid) {
					$user = $users[$uid];
					$enabled = [];
					foreach (GrantMatrix::MODULE_APPS as $module => $app) {
						$enabled[$module] = !$grantsOnly && ($app === '' || $app === 'files'
							|| ($user !== null && AppEnablement::forUser($this->apps, $app, $user)));
					}
					$candidates = [];
					foreach ($ids[$uid] as $gid) {
						if (isset($groups[IdentityKey::group($gid)])) {
							$candidates[] = $groups[IdentityKey::group($gid)];
						}
					}
					$logs = $grantsOnly ? ['available' => false, 'permitted' => false]
						: $this->logs->read($user === null ? null : $uid, $ids[$uid]);
					// Read inside the revision window: every scope write bumps the revision, so a scope saved while
					// the snapshot was assembled repeats it instead of pairing new rows with old grants. A failed read
					// is kept as unavailable for the scope modules only.
					$scope = $grantsOnly ? null : ScopeGuard::read($this->scopes, $user === null ? null : $uid, $this->groupScopes, $ids[$uid]);
					$parts[$uid] = [$raw[$uid], $candidates, $user !== null && $user->isEnabled(), $enabled, $logs, $scope];
				}
				$after = $this->state->state();
				$this->writer->assertUsable();
				if ($before['revision'] === $after['revision'] && $before['auth_epoch'] === $after['auth_epoch']) {
					$contexts = [];
					foreach ($parts as $uid => [$userRaw, $candidates, $account, $enabled, $logs, $scope]) {
						$contexts[$uid] = new PolicyOperationContext($after['revision'], $this->writer, $userRaw, $candidates,
							$account, $service, $enabled, $logs['available'], $logs['permitted'], $scope, $grantsOnly, $blocked, $capabilityReasons);
					}
					return $contexts;
				}
			}
			throw new PolicyUnavailable('Policy changed while assembling the operation');
		} catch (Throwable $e) {
			if ($e instanceof PolicyUnavailable) {
				throw $e;
			}
			throw new PolicyUnavailable('Cannot assemble policy operation', previous: $e);
		}
	}

	/** @return array<string,array{code:string,version?:string,minimum?:string,exclusiveMaximum?:string}> By module. */
	private function capabilityReasons(): array {
		$reasons = [];
		$news = $this->news->incompatibility();
		if ($news !== null) {
			$reasons['news'] = ['code' => $news];
			if ($news === NewsAvailability::VERSION && ($version = $this->news->unsupportedVersion()) !== null) {
				$reasons['news']['version'] = $version;
			}
		}
		if (($activity = $this->activity->capabilityReason()) !== null) {
			$reasons['activity'] = $activity;
		}
		return $reasons;
	}

	/** @return list<string> every user policy key: eligibility, connection, operation grants and module denials */
	private static function keys(): array {
		$keys = [GrantPolicy::ELIGIBLE_KEY, GrantPolicy::CONNECTED_KEY];
		foreach (GrantCatalog::CATALOG as $module => $operations) {
			foreach ($operations as $operation) {
				$keys[] = 'grant_' . $module . '_' . $operation;
			}
		}
		foreach (array_keys(GrantCatalog::CATALOG) as $module) {
			$keys[] = ModuleDenial::key($module);
		}
		return $keys;
	}
}
