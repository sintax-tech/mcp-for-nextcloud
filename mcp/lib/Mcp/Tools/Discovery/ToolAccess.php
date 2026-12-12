<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools\Discovery;

use InvalidArgumentException;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCA\Mcp\Access\Grants\GrantMatrix;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\GrantUnknown;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCP\App\IAppManager;
use OCP\IUserManager;

/**
 * Whether one user may see and call one tool now, for {@see \OCA\Mcp\Mcp\Tools\ToolRegistry}, in a fixed order:
 * the capabilities the tool requires, then the grant, Guests and every optional app it names.
 *
 * A tool whose capabilities are missing is hidden and uncallable for the request, whatever
 * the grant says, before the policy is read, as a legacy module hides a tool by leaving it out of its definitions.
 */
final class ToolAccess {
	/**
	 * @param GrantPolicy $policy grants of the user
	 * @param IAppManager $appManager app enablement and versions
	 * @param IUserManager $userManager resolves the user for the app gate
	 * @param GuestRestrictions|null $guests the apps Guests allows a guest; null only in tests without Guests
	 * @param CapabilityRegistry $capabilities installation and client capabilities of the request
	 */
	public function __construct(
		private readonly GrantPolicy $policy,
		private readonly IAppManager $appManager,
		private readonly IUserManager $userManager,
		private readonly ?GuestRestrictions $guests,
		private readonly CapabilityRegistry $capabilities,
	) {
	}

	/**
	 * The grant decides after the capabilities: the tool's operation, or any of the alternatives it lists in
	 * `grantAnyOf` when the kind of write depends on the arguments (files_share shares with a person under `share`
	 * and creates a public link under `link`), or any usable module pair of `moduleGrantsAnyOf` for a multi-module
	 * read. A tool listing alternatives must check the one each call needs itself; the registry only lets the call in.
	 * With no alternative granted and one unknown, the answer is unknown (GrantUnknown/PolicyUnavailable, 503), never a denial.
	 *
	 * Every operation of `grantAllOf` must be granted as well: a tool that needs two grants is neither listed nor called
	 * with one of them. An unknown conjunct answers unknown (GrantUnknown or PolicyUnavailable), never an allow.
	 *
	 * @param array{module:string, operation:string, grantAnyOf?:list<string>, grantAllOf?:list<string>, moduleGrantsAnyOf?:array<string, string>, app?:string, apps?:list<string>, requires?:list<string>} $definition tool definition
	 * @param string $userId authenticated user
	 * @return bool whether the user may see and call the tool
	 * @throws GrantUnknown when the grant of the tool is unknown for this user
	 * @throws PolicyUnavailable when the policy or a role cannot be read
	 */
	public function allowed(array $definition, string $userId): bool {
		if (!$this->capabilities->supportsAll($definition['requires'] ?? [])) {
			return false;
		}
		if (($definition['moduleGrantsAnyOf'] ?? []) !== []) {
			if ($this->policy->moduleDenied($userId, $definition['module'])
				|| !$this->anyModuleAllowed($definition['moduleGrantsAnyOf'], $userId)) {
				return false;
			}
		} else {
			try {
				// Three-valued "any of": a known Allow wins over an unknown alternative, whatever their order.
				$granted = $this->policy->grantedAny($userId, $definition['module'], $definition['grantAnyOf'] ?? [$definition['operation']]);
			} catch (InvalidArgumentException) {
				return false;
			}
			if (!$granted) {
				return false;
			}
		}
		foreach ($definition['grantAllOf'] ?? [] as $operation) {
			try {
				if (!$this->policy->granted($userId, $definition['module'], $operation)) {
					return false;
				}
			} catch (InvalidArgumentException) {
				return false;
			}
		}
		$apps = ToolDefinition::requiredApps($definition);
		// A guest reaches a module only when Guests allows the app behind it, and every app the tool names.
		if ($this->guests !== null) {
			foreach ([GrantMatrix::MODULE_APPS[$definition['module']] ?? '', ...$apps] as $app) {
				if (!$this->guests->allowsApp($userId, $app)) {
					return false;
				}
			}
		}
		if ($apps === []) {
			return true;
		}
		$user = $this->userManager->get($userId);
		if ($user === null) {
			return false;
		}
		foreach ($apps as $app) {
			// An optional app in a version older than MCP supports counts as off (AppEnablement::MINIMUM_VERSIONS).
			if (!AppEnablement::forUser($this->appManager, $app, $user)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Three-valued "any of" across modules: a known usable Allow wins over a denied or unknown alternative, whatever
	 * their order; without one, an unknown grant rethrows GrantUnknown; PolicyUnavailable always propagates.
	 *
	 * @param array<string, string> $moduleGrants module => operation alternatives
	 * @param string $userId authenticated user
	 * @return bool whether at least one listed module is granted, allowed by Guests and enabled for the user
	 * @throws GrantUnknown when no alternative is usable and at least one grant is unknown
	 * @throws PolicyUnavailable when the policy or a role cannot be read
	 */
	private function anyModuleAllowed(array $moduleGrants, string $userId): bool {
		$unknown = null;
		$granted = [];
		foreach ($moduleGrants as $module => $operation) {
			try {
				if ($this->policy->granted($userId, $module, $operation)) {
					$granted[] = $module;
				}
			} catch (GrantUnknown $e) {
				$unknown ??= $e;
			} catch (InvalidArgumentException) {
				continue;
			}
		}
		foreach ($granted as $module) {
			if ($this->moduleUsable($module, $userId)) {
				return true;
			}
		}
		if ($unknown !== null) {
			throw $unknown;
		}
		return false;
	}

	/** Whether Guests and app enablement allow the user to reach the app behind one grant module. */
	private function moduleUsable(string $module, string $userId): bool {
		$app = GrantMatrix::MODULE_APPS[$module] ?? '';
		if ($this->guests !== null && !$this->guests->allowsApp($userId, $app)) {
			return false;
		}
		if ($app === '' || $app === 'files') {
			return true;
		}
		$user = $this->userManager->get($userId);
		return $user !== null && AppEnablement::forUser($this->appManager, $app, $user);
	}
}
