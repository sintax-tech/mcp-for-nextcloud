<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Tables\Checking\TableScope;

/** Public view counts describe the scoped column projection; the unchanged signature uses the operation's actor. */
final class ScopedDiscoveryShapes extends DiscoveryShapes {
	/** @param DiscoveryShapes $inner Existing metadata shape. @param GrantPolicy $policy Current operation actor/snapshot. @param ColumnLookup $columns Scoped columns. */
	public function __construct(private DiscoveryShapes $inner, private GrantPolicy $policy, private ColumnLookup $columns) {}
	/** @param object $table Admitted native metadata. @param bool $manages Native permission. @param string $userId Actor. @return array<string,mixed> Existing table shape. */
	public function table(object $table, bool $manages, string $userId): array {
		(new TableScope($this->policy))->require($userId, $table->getId());
		return $this->inner->table($table, $manages, $userId);
	}
	/** @param object $view Admitted native view. @param list<string> $via Discovery origins. @return array<string,mixed> Shape with scoped column count. */
	public function view(object $view, array $via): array {
		$uid = $this->policy->operationUser() ?? throw new PolicyUnavailable('Tables scope requires one policy operation.');
		$scope = new TableScope($this->policy);
		if (!$scope->restricted($uid)) return $this->inner->view($view, $via);
		$scope->require($uid, $view->getTableId());
		$columns = $this->columns->forView($uid, $view->getId());
		return array_replace($this->inner->view($view, $via), ['columnCount' => count($columns)]);
	}
}
