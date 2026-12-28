<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Platform\FileAccess;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** What {@see ContentOverwrite} answers instead of a success. Its message says whether anything was written. */
final class OverwriteRefused extends ToolFailure {
}
