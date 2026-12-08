<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/** Composes the global denial with a module's existing native ACL and resource scope checks. */
final class CollectionExclusionGuard {
	/** @param CollectionExclusions $exclusions Current global policy, reread at each admission. */
	public function __construct(private CollectionExclusions $exclusions) {
	}

	/**
	 * @param CollectionIdentity $identity Collection resolved without exposing its content.
	 * @return void An unexcluded collection still needs all existing permission checks.
	 * @throws ToolFailure When excluded, with the same response as a missing resource.
	 * @throws PolicyUnavailable When policy cannot be safely established.
	 */
	public function assertAllowed(CollectionIdentity $identity): void {
		if ($this->exclusions->excludes($identity)) {
			throw new ToolFailure(CommonMessages::notFound());
		}
	}
}
