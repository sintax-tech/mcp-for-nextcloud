<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\Access\Policy\MembershipReader;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\IUserManager;

/** Stores each policy under its own key so revoking a row cannot overwrite another administrator's change. */
final class ConfirmationPolicies {
	public const PREFIX = 'confirmation_policy_';

	/**
	 * @param IAppConfig $config native app configuration
	 * @param IUserManager $users native account directory
	 * @param MembershipReader $memberships exact live group IDs
	 */
	public function __construct(private IAppConfig $config, private IUserManager $users, private MembershipReader $memberships) {}

	/** @return array<string,?ConfirmationPolicy> rows keyed by ID, with invalid rows visible to the administrator */
	public function all(): array {
		$policies = [];
		foreach ($this->config->getKeys('mcp') as $key) {
			if (str_starts_with($key, self::PREFIX)) {
				$id = substr($key, strlen(self::PREFIX));
				$policies[$id] = $this->find($id);
			}
		}
		return $policies;
	}

	/** @param ConfirmationPolicy $policy validated policy @return string ID displayed to the administrator */
	public function add(ConfirmationPolicy $policy): string {
		$id = 'p' . bin2hex(random_bytes(8));
		if (!$this->config->setValueArray('mcp', self::PREFIX . $id, get_object_vars($policy))) {
			throw new \RuntimeException('Could not store confirmation policy');
		}
		return $id;
	}

	/** @param string $id policy ID @return void */
	public function revoke(string $id): void {
		$this->config->deleteKey('mcp', self::PREFIX . $id);
	}

	/** @param string $id policy ID @return ?ConfirmationPolicy valid policy, if still present */
	public function find(string $id): ?ConfirmationPolicy {
		try {
			return ConfirmationPolicy::fromArray($this->config->getValueArray('mcp', self::key($id)));
		} catch (\InvalidArgumentException|AppConfigTypeConflictException|\JsonException|\TypeError) {
			return null;
		}
	}

	/** @param ConfirmationPolicy $policy candidate @param string $actor authenticated account @return bool live match */
	public function includes(ConfirmationPolicy $policy, string $actor): bool {
		if (in_array($actor, $policy->users, true)) {
			return true;
		}
		if ($policy->groups === [] || ($user = $this->users->get($actor)) === null || $user->getUID() !== $actor) {
			return false;
		}
		$memberships = $this->memberships->read($user);
		foreach ($policy->groups as $group) {
			if (in_array($group, $memberships, true)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Revoke a whole matching rule so cleanup cannot recreate a policy another administrator just revoked.
	 *
	 * @param string $subject exact UID or GID deleted by Nextcloud
	 * @param bool $group whether the subject is a group
	 * @return \Generator<int,string> IDs after each successful revocation
	 */
	public function revokeForDeletedSubject(string $subject, bool $group): \Generator {
		foreach ($this->all() as $id => $policy) {
			if ($policy !== null && in_array($subject, $group ? $policy->groups : $policy->users, true)) {
				$this->revoke($id);
				yield $id;
			}
		}
	}

	/** @param string $id policy ID @return string config key */
	private static function key(string $id): string {
		if (!preg_match('/\Ap[0-9a-f]{16}\z/D', $id)) {
			throw new \InvalidArgumentException('Invalid policy ID');
		}
		return self::PREFIX . $id;
	}
}
