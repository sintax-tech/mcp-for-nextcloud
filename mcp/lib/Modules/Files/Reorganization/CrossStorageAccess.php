<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages;

/** Checks the additional administrator grant after the destination reveals a storage boundary. */
final class CrossStorageAccess {
	/** @param GrantPolicy $policy current authenticated request's policy */
	public function __construct(private readonly GrantPolicy $policy) {
	}

	/**
	 * The registry already requires files.move; this check only adds files.move_across.
	 *
	 * @param string|null $userId authenticated actor, never the owner of a shared source
	 * @return void
	 * @throws ToolFailure when the additional permission or the authenticated actor is absent
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable when the policy is unreadable
	 */
	public function assertGranted(?string $userId): void {
		if ($userId === null || $userId === '' || !$this->policy->granted($userId, 'files', 'move_across')) {
			throw new ToolFailure(ReorganizationMessages::crossStorage());
		}
	}
}
