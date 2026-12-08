<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\Mcp\Tools\ToolDefinition;

/** Common static Files schema construction. */
final class FilesSchema {
	/** Static definitions only. */
	private function __construct() {
	}
	/**
	 * @param array<string,mixed> $row tool metadata and JSON input schema, optionally with `meta` for the tool's `_meta`
	 * @return ToolDefinition its unchanged catalog definition
	 */
	public static function definition(array $row): ToolDefinition {
		return new ToolDefinition($row['name'], $row['module'], $row['operation'], $row['description'], $row['inputSchema'], $row['app'] ?? null, $row['grantAnyOf'] ?? null, $row['destructiveHint'] ?? false, $row['requires'] ?? [], $row['apps'] ?? [], $row['argumentGrants'] ?? [], $row['meta'] ?? []);
	}
	/**
	 * @param int $maximum largest page a call may ask for
	 * @param int $default page size when the caller gives none
	 * @param string $description what the limit counts
	 * @return array<string,mixed> the schema of a page-size argument
	 */
	public static function limit(int $maximum, int $default, string $description): array {
		return ['type' => 'integer', 'minimum' => 1, 'maximum' => $maximum, 'default' => $default, 'description' => $description];
	}

	/**
	 * @param string $description what the offset skips
	 * @return array<string,mixed> the schema of a page-offset argument, from 0
	 */
	public static function offset(string $description): array {
		return ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => $description];
	}

	/**
	 * @param array<string, array<string, mixed>> $properties
	 * @param list<string> $required
	 * @return array<string, mixed>
	 */
	public static function schema(array $properties, array $required = []): array {
		$schema = ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false];
		return $required === [] ? $schema : $schema + ['required' => $required];
	}
}
