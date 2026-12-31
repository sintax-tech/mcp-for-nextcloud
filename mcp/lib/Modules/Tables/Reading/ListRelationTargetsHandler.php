<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult};
use OCA\Mcp\Modules\Tables\Checking\TableScopeRefusal;
use OCA\Mcp\Modules\Tables\Presentation\{RelationMessages, TablesMessages};
use OCA\Mcp\Modules\Tables\TablesUnavailableException;

/** Backs `tables_list_relation_targets`: one page of the tables and views a relation column can point to. */
final class ListRelationTargetsHandler {
	/** MCP tool name this handler serves. */
	public const TOOL = 'tables_list_relation_targets';

	/** @param RelationTargets $targets readable tables and views with their labels */
	public function __construct(private RelationTargets $targets) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments: limit, offset
	 * @param string $userId authenticated user UID
	 * @return array{content:list<array{type:string, text:string}>} MCP result
	 * @throws ToolFailure when the Tables app failed
	 * @throws TablesUnavailableException when Tables is not available for the user
	 */
	public function handle(array $arguments, string $userId): array {
		$page = TablesPage::of($this->targets->readable($userId), (int)($arguments['limit'] ?? TablesPage::DEFAULT_LIMIT), (int)($arguments['offset'] ?? 0));
		$targets = [];
		foreach ($page['items'] as $target) {
			try {
				$targets[] = $this->targets->describe($target, $userId);
			} catch (TableScopeRefusal) {
				// One view that points outside the scope does not take the page with it, and is not named.
			}
		}
		$omitted = count($page['items']) - count($targets);
		return ToolResult::json([
			'targets' => $targets,
			...($omitted === 0 ? [] : ['omitted' => $omitted, 'omittedNotice' => RelationMessages::omitted()]),
			'total' => $page['total'],
			'hasMore' => $page['hasMore'],
			'nextOffset' => $page['nextOffset'],
			'notice' => TablesMessages::UNTRUSTED_NOTICE,
		]);
	}
}
