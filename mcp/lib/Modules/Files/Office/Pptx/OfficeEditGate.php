<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Pptx;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;

/**
 * Enforces the paired grants for PPTX editing before any file or content read: the tool's own opt-in
 * `files.office_edit` and the general `files.edit` grant. Both fail closed when denied or unreadable.
 */
final class OfficeEditGate {
	/** @param GrantPolicy $policy live grant policy */
	public function __construct(private GrantPolicy $policy) {
	}

	/**
	 * @param string $uid authenticated actor
	 * @return void
	 * @throws ToolFailure when either files.office_edit or files.edit is denied
	 * @throws PolicyUnavailable when the policy is unknown or cannot be read
	 */
	public function assertAllowed(string $uid): void {
		if (!$this->policy->granted($uid, 'files', 'office_edit')) {
			throw new ToolFailure(OfficePptxMessages::officeEditGrantRequired());
		}
		if (!$this->policy->granted($uid, 'files', 'edit')) {
			throw new ToolFailure(OfficePptxMessages::editGrantRequired());
		}
	}
}
