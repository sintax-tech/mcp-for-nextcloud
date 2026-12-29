<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Modules\Tables\Checking\{TableParents, TableReferences};
use OCA\Mcp\Modules\Tables\Presentation\DeletionMessages;

/**
 * The one call that deletes a view: ViewService::delete(). Tables removes the shares of the view and its place in the
 * applications before the view itself, each on its own, so a view that is still there after an error may already have
 * lost them. The rows belong to the table and are not touched.
 */
final class ViewRemover {
	/**
	 * @param SchemaServices $services native services behind the session check
	 * @param TableReferences $references scope of the user
	 * @param TableParents $parents reads the view again, without a cache
	 */
	public function __construct(private SchemaServices $services, private TableReferences $references, private TableParents $parents) {
	}

	/**
	 * @param int $viewId view to delete
	 * @param string $userId authenticated user UID
	 * @return bool whether Tables also finished what it does after the deletion, such as Activity
	 * @throws UncertainWriteFailure when the view is still there or cannot be read again
	 */
	public function remove(int $viewId, string $userId): bool {
		$this->references->require($userId, 'view', $viewId);
		$views = $this->services->get('views', $userId);
		$failure = null;
		try {
			$views->delete($viewId, $userId);
		} catch (\Throwable $e) {
			$failure = $e;
		}
		try {
			$gone = $this->parents->tableOf($userId, 'view', $viewId) === null;
		} catch (\Throwable $e) {
			throw new UncertainWriteFailure(DeletionMessages::viewUncertain($viewId), 0, $failure ?? $e);
		}
		if (!$gone) {
			throw new UncertainWriteFailure(DeletionMessages::viewKept($viewId), 0, $failure);
		}
		return $failure === null;
	}
}
