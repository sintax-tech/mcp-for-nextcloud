<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants;

/** Reports the Mail tools the installed Mail app cannot serve to effective access readers. */
interface MailToolsAvailability {
	/** @return array{code:string,operations:list<string>,tools:list<string>}|null why single tools are missing, null when none is */
	public function capabilityReason(): ?array;
}
