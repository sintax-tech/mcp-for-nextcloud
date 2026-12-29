<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Applications;

use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult};
use OCA\Mcp\Modules\Tables\Checking\TableReferences;
use OCA\Mcp\Modules\Tables\Integration\{ApplicationNative, SchemaNativeCalls};
use OCA\Mcp\Modules\Tables\Presentation\{ApplicationMessages, TablesMessages, TablesText};

/** Intersects the native application and item visibility with the MCP table scope. */
final class ApplicationReader {
	/**
	 * @param ApplicationNative $native Actor-visible contexts.
	 * @param TableReferences $scope MCP table and view scope.
	 */
	public function __construct(private ApplicationNative $native, private TableReferences $scope) {}

	/** @param array $arguments Pagination arguments. @param string $uid Caller. @return array MCP response. */
	public function listing(array $arguments, string $uid): array {
		$rows = $this->native->list($uid);
		usort($rows, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);
		$permissions = $this->native->permissions($uid);
		$visible = [];
		foreach ($rows as $row) {
			$shown = $this->visible($row, $permissions, $uid);
			if ($shown !== null) $visible[] = $shown;
		}
		$offset = $arguments['offset'] ?? 0;
		$limit = $arguments['limit'] ?? 20;
		return ToolResult::json(['applications' => array_slice($visible, $offset, $limit),
			'nextOffset' => $offset + $limit < count($visible) ? $offset + $limit : null, 'notice' => TablesMessages::UNTRUSTED_NOTICE]);
	}

	/** @param int $id Application ID. @param string $uid Caller. @return array MCP response. */
	public function read(int $id, string $uid): array {
		$row = $this->native->read($id, $uid);
		$visible = $this->visible($row, $this->native->permissions($uid), $uid);
		return ToolResult::json(['application' => $visible ?? throw new ToolFailure(ApplicationMessages::refused()),
			'notice' => TablesMessages::UNTRUSTED_NOTICE]);
	}

	/** @param array $row Native application. @return array Safe metadata only. */
	public static function metadata(array $row): array {
		return ['name' => TablesText::display($row['name'], true), 'icon' => TablesText::display($row['iconName']),
			'description' => TablesText::display($row['description'], true)];
	}

	/** @param array $row Native application. @param object $permissions Native permissions. @param string $uid Caller. @return array|null Whitelisted application and admitted items. */
	private function visible(array $row, object $permissions, string $uid): ?array {
		$items = [];
		foreach (ApplicationItems::of($row) as $node) {
			if (!$this->scope->allows($uid, $node['type'], $node['id'])) continue;
			$type = $this->native->nodeType($node['type'], $uid);
			if (!SchemaNativeCalls::run(fn (): bool => $permissions->canAccessNodeById($type, $node['id'], $uid))) continue;
			$items[] = ApplicationItems::present($node);
		}
		if ($items === [] && $this->scope->restricted($uid)) return null;
		return ['id' => $row['id']] + self::metadata($row) + ['items' => $items];
	}
}
