<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Platform\FileAccess;

use OCA\Mcp\Mcp\Tools\Results\PartialWriteFailure;

/** {@see ContentOverwrite} wrote, but nobody knows what it replaced: neither a success nor a refusal. */
final class OverwriteUnconfirmed extends PartialWriteFailure {
}
