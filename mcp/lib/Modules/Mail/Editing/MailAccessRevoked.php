<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Editing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** The MCP grant or scope that admitted a list of messages was taken away while it ran. */
final class MailAccessRevoked extends ToolFailure {
}
