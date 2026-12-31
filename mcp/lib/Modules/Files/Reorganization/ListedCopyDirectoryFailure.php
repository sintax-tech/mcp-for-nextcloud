<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reorganization;

use OCA\Mcp\Mcp\Tools\Results\PartialWriteFailure;

/** A directory was created and observed but the copy could not proceed through it. */
final class ListedCopyDirectoryFailure extends PartialWriteFailure {
}
