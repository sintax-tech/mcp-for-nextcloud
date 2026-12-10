<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News\Presentation;

use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\News\Integration\NewsCapabilities;
use stdClass;

/** Builds News read-only tool definitions without touching News services. */
final class NewsSchema {
	/** Static helper only. */
	private function __construct() {
	}

	/**
	 * @param string $name Published tool name.
	 * @param string $description Model-facing tool description.
	 * @param array<string, array<string, mixed>> $properties Declared input properties.
	 * @param list<string> $required Required property names.
	 * @return ToolDefinition Read-only News tool definition gated by news.read and news.native.
	 */
	public static function definition(string $name, string $description, array $properties, array $required = []): ToolDefinition {
		$schema = [
			'type' => 'object',
			'properties' => $properties === [] ? new stdClass() : $properties,
			'additionalProperties' => false,
		];
		if ($required !== []) {
			$schema['required'] = $required;
		}
		return new ToolDefinition(
			name: $name,
			module: 'news',
			operation: 'read',
			description: $description,
			inputSchema: $schema,
			app: 'news',
			requires: [NewsCapabilities::KEY],
		);
	}

	/**
	 * @param string $description Parameter description.
	 * @param int|null $minimum Inclusive minimum.
	 * @param int|null $maximum Inclusive maximum.
	 * @param int|null $default Default applied by the validator when omitted.
	 * @return array<string, mixed> Integer JSON schema property.
	 */
	public static function integer(string $description, ?int $minimum = null, ?int $maximum = null, ?int $default = null): array {
		$property = ['type' => 'integer', 'description' => $description];
		if ($minimum !== null) {
			$property['minimum'] = $minimum;
		}
		if ($maximum !== null) {
			$property['maximum'] = $maximum;
		}
		if ($default !== null) {
			$property['default'] = $default;
		}
		return $property;
	}

	/**
	 * @param string $description Parameter description.
	 * @return array<string, mixed> Boolean JSON schema property.
	 */
	public static function boolean(string $description): array {
		return ['type' => 'boolean', 'description' => $description];
	}
}
