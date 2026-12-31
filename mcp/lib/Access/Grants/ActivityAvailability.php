<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants;

/** Reports the installation-level Activity capability to effective access readers. */
interface ActivityAvailability {
	/** @return array{code:string,version?:string,minimum?:string,exclusiveMaximum?:string}|null The failed capability check. */
	public function capabilityReason(): ?array;
}
