<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Access\ResourceScope\Identity;

/** Talk 24/25's full public route shape; historical and SIP tokens remain byte-exact strings. */
final class TalkTokenIdentity implements ScopeIdentity {
	/** {@inheritDoc} */
	public function accepts(string $id): bool { return preg_match('/\A[a-z0-9]{4,30}\z/', $id) === 1; }
	/** {@inheritDoc} */
	public function compare(string $a, string $b): int { return strcmp($a, $b); }
}
