<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Attaching;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** One source of a list can no longer be read as approved; nothing was written for it and the next items may go on. */
final class SourceUnavailable extends ToolFailure {
}
