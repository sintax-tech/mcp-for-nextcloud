<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCP\IAppConfig;
use OCP\IGroupManager;

/** Stores each policy under its own key so revoking a row cannot overwrite another administrator's change. */
final class ConfirmationPolicies {
	public const PREFIX = 'confirmation_policy_';

	/** @param IAppConfig $config native app configuration @param IGroupManager $groups live group directory */
	public function __construct(private IAppConfig $config, private IGroupManager $groups) {}

	/** @return array<string,ConfirmationPolicy> valid policies keyed by ID */
	public function all(): array {
		$policies = [];
		foreach ($this->config->getKeys('mcp') as $key) {
			if (str_starts_with($key, self::PREFIX)) {
				$id = substr($key, strlen(self::PREFIX));
				if (($policy = $this->find($id)) !== null) {
					$policies[$id] = $policy;
				}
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
		$this->config->deleteKey('mcp', self::key($id));
	}

	/** @param string $id policy ID @return ?ConfirmationPolicy valid policy, if still present */
	public function find(string $id): ?ConfirmationPolicy {
		try {
			return ConfirmationPolicy::fromArray($this->config->getValueArray('mcp', self::key($id)));
		} catch (\InvalidArgumentException) {
			return null;
		}
	}

	/** @param ConfirmationPolicy $policy candidate @param string $actor authenticated account @return bool live match */
	public function includes(ConfirmationPolicy $policy, string $actor): bool {
		if (in_array($actor, $policy->users, true)) {
			return true;
		}
		foreach ($policy->groups as $group) {
			if ($this->groups->isInGroup($actor, $group) === true) {
				return true;
			}
		}
		return false;
	}

	/** @param string $id policy ID @return string config key */
	private static function key(string $id): string {
		if (!preg_match('/\Ap[0-9a-f]{16}\z/D', $id)) {
			throw new \InvalidArgumentException('Invalid policy ID');
		}
		return self::PREFIX . $id;
	}
}
