<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

/** Explicit refusal before writing an envelope beyond the declared count/byte capacity. */
final class EventRuleLimit extends \InvalidArgumentException {
	/** No native identity, other actor, current policy count or raw payload enters the refusal. */
	public function __construct() { parent::__construct('Event exclusion policy capacity exceeded'); }
}
