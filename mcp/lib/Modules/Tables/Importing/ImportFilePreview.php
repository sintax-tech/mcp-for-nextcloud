<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

/** Plans the import of one file without applying it. */
final class ImportFilePreview {
	/** @param ImportPlan $plans reads the file and the table */
	public function __construct(private ImportPlan $plans) {
	}

	/** @param array<string, mixed> $arguments validated arguments @param string $userId authenticated user UID @return array<string, mixed> signed plan */
	public function preview(array $arguments, string $userId): array {
		return $this->plans->read($arguments, $userId)->plan;
	}
}
