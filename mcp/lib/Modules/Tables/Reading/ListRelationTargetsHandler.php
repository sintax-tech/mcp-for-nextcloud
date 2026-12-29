<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult};
use OCA\Mcp\Modules\Tables\Presentation\TablesMessages;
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
		return ToolResult::json([
			'targets' => array_map(fn (array $target): array => $this->targets->describe($target, $userId), $page['items']),
			'total' => $page['total'],
			'hasMore' => $page['hasMore'],
			'nextOffset' => $page['nextOffset'],
			'notice' => TablesMessages::UNTRUSTED_NOTICE,
		]);
	}
}
