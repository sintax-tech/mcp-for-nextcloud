<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants;

/** Reports the installation-level Tables capability to effective access readers. */
interface TablesAvailability {
	/** @return array{code:string,version?:string,supportedVersions?:list<string>,operations:list<string>,tools?:list<string>,also?:list<array{code:string,tools:list<string>,operations?:list<string>}>}|null Compatibility reason for the affected operations, or for single tools; `also` names tools missing for another reason. */
	public function capabilityReason(): ?array;
}
