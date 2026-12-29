<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Platform\Text\VisibleText;

/** Public wording and display projection for direct Tables access. */
final class NodeShareText {
	/** Native permission names and their display order. */
	public const PERMISSIONS = ['read', 'create', 'update', 'delete', 'manage'];
	/** @return string Published scope of the direct listing. */
	public static function directNotice(): string {
		return Translator::t('This list shows direct shares and applications you can see. It does not calculate effective access.');
	}
	/** @return string An explanation of the manage bit. */
	public static function manageNotice(): string {
		return Translator::t('Granting manage permission lets this recipient share the table or view with others.');
	}
	/** @param array<string,mixed> $value Display data. @return array<string,mixed> Marked third-party labels with exact technical IDs. */
	public static function display(array $value): array {
		return VisibleText::fields($value, ['title', 'name', 'recipientName']);
	}
}
