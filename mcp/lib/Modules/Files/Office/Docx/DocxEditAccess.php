<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Office\Docx;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
/** Requires both grants before any file metadata or content is read. */
final class DocxEditAccess {
	/** @param GrantPolicy $policy current effective grants */
	public function __construct(private GrantPolicy $policy) {}
	/** @param string $uid actor @return void */
	public function require(string $uid): void {
		if (!$this->policy->granted($uid, 'files', 'office_edit') || !$this->policy->granted($uid, 'files', 'edit')) {
			throw new ToolFailure(Translator::t('Editing Office documents requires both files.office_edit and files.edit.'));
		}
	}
}
