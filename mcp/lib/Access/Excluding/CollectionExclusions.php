<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** Global administrative deny rules, independent of native ACLs, grants and resource scopes. */
interface CollectionExclusions {
	/** @return array<string,true> Complete validated identity set for one admission or batch; never cached across operations.
	 * @throws PolicyUnavailable When any part of the current document cannot be read or validated.
	 */
	public function snapshot(): array;

	/**
	 * @param CollectionIdentity $identity The current native collection of the requested content or effect.
	 * @return bool Whether the collection is excluded; false never grants native or MCP permission.
	 * @throws PolicyUnavailable When the rules cannot be read and validated.
	 */
	public function excludes(CollectionIdentity $identity): bool;
	/** @param string $kind Supported collection family. @return bool Whether shortcuts must apply collection filtering.
	 * @throws PolicyUnavailable When the complete policy cannot be read and validated, even if no matching rule exists.
	 */
	public function hasExclusions(string $kind): bool;

}
