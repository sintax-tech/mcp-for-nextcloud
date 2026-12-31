<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Writing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** The user may not, or may no longer, do to the table what a list of rows needs. Between two rows it ends the list. */
final class RowAccessRevoked extends ToolFailure {
}
