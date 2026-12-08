<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope\Groups;

use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** Known unsupported restriction source; policy consumers still fail closed as for any unavailable source. */
final class UnsupportedGroupSource extends PolicyUnavailable {}
