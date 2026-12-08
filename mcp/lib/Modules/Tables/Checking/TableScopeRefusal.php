<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Checking;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\TablesMessages;

/** A scope refusal known to precede the native attempt; never an uncertain native write. */
final class TableScopeRefusal extends ToolFailure {
	/** @param string|null $message Existing generic refusal of the calling tool family. */
	public function __construct(?string $message = null) { parent::__construct($message ?? TablesMessages::notFound()); }
}
