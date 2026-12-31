<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Creation;

/** Shows every row of the list before the actor confirms it. */
final class CreateRowsPreview {
	/** @param CreateRowsPlan $plans read-only plans of a list of rows */
	public function __construct(private CreateRowsPlan $plans) {
	}

	/** @param array<string, mixed> $arguments validated arguments @param string $userId authenticated user UID @return array<string, mixed> signed plan */
	public function preview(array $arguments, string $userId): array {
		return $this->plans->build(CreateRowsRequest::of($arguments), $userId)['plan'];
	}
}
