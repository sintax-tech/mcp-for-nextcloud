<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Writing;

/**
 * A value Tables itself does not take now although it fits its column: a unique value another row has, or a related row
 * that is gone. It belongs to one row only, and nothing was written for it.
 */
final class RowValueConflict extends RowCellRefusal {
}
