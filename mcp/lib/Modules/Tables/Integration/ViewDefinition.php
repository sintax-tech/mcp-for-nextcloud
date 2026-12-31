<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** The view a deletion loses, read once as plain values: what Tables stored and its saved filter as it is shown. */
final class ViewDefinition {
	/** @param SchemaTargetReader $targets view under the native manage permission and the scope @param SavedViewFilter $filters its readable filter */
	public function __construct(private SchemaTargetReader $targets, private SavedViewFilter $filters) {
	}

	/**
	 * @param int $viewId view
	 * @param string $userId authenticated user UID
	 * @return array{tableId:int, title:string, stored:array<string, mixed>, filter:list<list<array<string, mixed>>>} its table, title, everything Tables stored of it for the plan state, and the filter to show
	 * @throws ToolFailure when the user cannot open or manage the view, or it is federated
	 */
	public function read(int $viewId, string $userId): array {
		$view = $this->targets->target('view', $viewId, $userId);
		return [
			'tableId' => (int)$view->getTableId(),
			'title' => (string)$view->getTitle(),
			'stored' => ['view' => (array)$view->jsonSerialize(), 'rules' => [$view->getFilter(), $view->getSort()]],
			'filter' => $this->filters->of($view, $userId),
		];
	}
}
