<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\Platform\Text\VisibleText;

/** Projects user text as UTF-8 with invisible controls marked. */
final class FormsText {
	/** Cleans user-controlled text without cutting; the response budget reports any later cut.
	 * @param mixed $value Text from a native field.
	 * @return string Plain UTF8 data, not HTML execution or instructions.
	 */
	public static function clean(mixed $value, bool $multiline = false): string {
		return VisibleText::markControls(is_scalar($value) ? (string)$value : '', $multiline);
	}

	/** Wraps the complete read shape as untrusted data, including titles and nested options/messages.
	 * @param array<string,mixed> $data Whitelisted form data.
	 * @return array<string,mixed> Explicit untrusted envelope.
	 */
	public static function envelope(array $data): array { return ['untrusted' => ['notice' => FormsMessages::NOTICE] + $data]; }
}
