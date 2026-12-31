<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Creation;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\RowBatchMessages;

/** The table, the view or a column is not the approved one any more: no further row of the list may start. */
final class RowTargetChanged extends ToolFailure {
	/** Builds the failure with its one message. */
	public function __construct() {
		parent::__construct(RowBatchMessages::targetChanged());
	}
}
