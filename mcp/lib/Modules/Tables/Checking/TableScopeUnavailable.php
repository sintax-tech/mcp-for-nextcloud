<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Checking;

use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** Scope could not be evaluated before the schema attempt, distinct from an exception after a native effect. */
final class TableScopeUnavailable extends PolicyUnavailable {
	/** @param PolicyUnavailable $previous Pre-attempt policy/origin failure. */
	public function __construct(PolicyUnavailable $previous) { parent::__construct($previous->getMessage(), false, $previous); }
}
