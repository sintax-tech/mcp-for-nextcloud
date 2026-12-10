<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Messages shared by every Office editor (XLSX, DOCX, PPTX). */
final class OfficeEditingMessages {
	/** Static messages only. */
	private function __construct() {
	}

	/** @return string the refusal when files.edit is missing next to files.office_edit */
	public static function editNotGranted(): string {
		return Translator::t('Editing Office documents also requires the administrator to enable files.edit.');
	}
}
