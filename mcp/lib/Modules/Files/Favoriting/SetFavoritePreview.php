<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Favoriting;

/** Plans the personal favorite change without writing any relation. */
final class SetFavoritePreview {
	/** @param SetFavoritePlan $plans freshly admitted favorite state */
	public function __construct(private SetFavoritePlan $plans) {}

	/** @param array<string,mixed> $arguments validated path and explicit boolean @param string $uid actor @return array<string,mixed> signed preview */
	public function plan(array $arguments, string $uid): array {
		return $this->plans->build($uid, $arguments)['plan'];
	}
}
