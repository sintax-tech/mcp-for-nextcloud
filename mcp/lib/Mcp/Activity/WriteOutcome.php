<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

/** What a write call left behind, as far as its own result tells. */
enum WriteOutcome: string {
	/** The result reports the change without any reservation. */
	case Written = 'written';

	/** Something was, or may have been, changed: a partial, unverified or uncertain result. */
	case Incomplete = 'incomplete';

	/** Nothing was changed: a plan, a refusal or a change that was already in place. */
	case Nothing = 'nothing';
}
