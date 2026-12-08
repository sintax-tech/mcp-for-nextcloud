<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\L10n\Translator;

/** Resource-scope labels without names of inaccessible native parents. */
final class ScopeMessages {
	/** @param string $id Parent identity already exposed by an accessible view. @return string Generic translated label. */
	public static function viewParent(string $id): string { return Translator::t('Table %s (through accessible views)', [$id]); }
	/** Static messages only. */
	private function __construct() {}
}
