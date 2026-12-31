<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Deletion;

/** Plans the deletion of one view without applying it. */
final class DeleteViewPreview {
	/** @param ViewDeletionPlan $plans reads the view and builds its plan */
	public function __construct(private ViewDeletionPlan $plans) {
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments
	 * @param string $userId authenticated user UID
	 * @return array<string, mixed> the plan
	 */
	public function preview(array $arguments, string $userId): array {
		return $this->plans->read((int)$arguments['view_id'], $userId)['plan'];
	}
}
