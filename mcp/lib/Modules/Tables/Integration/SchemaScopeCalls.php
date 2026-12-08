<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Modules\Tables\Checking\TableScopeRefusal;
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/** Schema tools retain their common missing-object answer instead of the older Tables read wording. */
final class SchemaScopeCalls {
	/**
	 * @template T
	 * @param callable():T $check Read or pre-attempt scope guard; never the native effect.
	 * @return T Guarded value.
	 */
	public static function check(callable $check): mixed {
		try { return $check(); }
		catch (TableScopeRefusal $e) { throw new TableScopeRefusal(CommonMessages::notFound()); }
	}
	/** Static boundary only. */
	private function __construct() {}
}
