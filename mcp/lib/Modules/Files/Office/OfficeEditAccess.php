<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\OfficeEditingMessages;

/**
 * The second grant of every Office editor (XLSX, DOCX, PPTX): the registry already requires files.office_edit, and this
 * checks files.edit before any content is read.
 */
final class OfficeEditAccess {
	/** @param GrantPolicy $policy current authenticated request's policy */
	public function __construct(private readonly GrantPolicy $policy) {
	}

	/**
	 * @param string $userId authenticated actor
	 * @throws ToolFailure when files.edit is not granted to that actor
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable when the policy is unreadable
	 */
	public function assertGranted(string $userId): void {
		if ($userId === '' || !$this->policy->granted($userId, 'files', 'edit')) {
			throw new ToolFailure(OfficeEditingMessages::editNotGranted());
		}
	}
}
