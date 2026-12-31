<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Platform\FileAccess;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** {@see ContentOverwrite} wrote nothing. One that may have written is {@see OverwriteUnconfirmed}. */
final class OverwriteRefused extends ToolFailure {
}
