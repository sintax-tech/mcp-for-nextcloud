<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Apps;

/** Public installation branding used in packaged MCP Apps. */
interface InstanceBranding {
	/** @return array{name:string, accent:?string, logo:?string} display name, hexadecimal accent and bounded data URI */
	public function current(): array;
}
