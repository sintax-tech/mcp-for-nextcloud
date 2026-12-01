<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\{CollectionExclusions, CollectionIdentity};

/** Explicit valid empty collection policy for existing fixtures; production has no optional or permissive fallback. */
final class NoCollectionExclusions implements CollectionExclusions {
	/** {@inheritDoc} */
	public function snapshot(): array { return []; }
	/** {@inheritDoc} */
	public function excludes(CollectionIdentity $identity): bool { return false; }
	/** {@inheritDoc} */
	public function hasExclusions(string $kind): bool { return false; }
}
