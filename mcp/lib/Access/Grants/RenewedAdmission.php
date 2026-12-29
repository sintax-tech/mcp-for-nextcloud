<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants;

use OCA\Mcp\Access\Policy\PolicyUnavailable;

/**
 * Whether an operation is still admitted at this moment, for a call that writes many items and must stop once its access
 * is taken away. The snapshot of the open operation is dropped first, so this answer and every later read of the
 * operation, resource scopes included, see the policy as it is stored now.
 */
class RenewedAdmission {
	/** @param GrantPolicy $policy policy of the open operation */
	public function __construct(private GrantPolicy $policy) {
	}

	/**
	 * @param string $uid authenticated user of the operation
	 * @param string $module key of the grant catalog
	 * @param string $operation operation listed for the module in the catalog
	 * @param list<string> $resourceIds canonical identities of the resource in the scope of the module
	 * @return bool true while the service, the eligibility, the connection, the grant and the scope all admit it
	 * @throws PolicyUnavailable when any of them is unknown or cannot be read
	 */
	public function admits(string $uid, string $module, string $operation, array $resourceIds): bool {
		$this->policy->renew($uid);
		return $this->policy->canConnect($uid) && $this->policy->granted($uid, $module, $operation)
			&& $this->policy->scopeSnapshot($uid)->allows($module, $resourceIds);
	}
}
