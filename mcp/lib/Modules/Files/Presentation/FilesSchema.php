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
	 * @param array<string,mixed> $row tool metadata and JSON input schema
	 * @return ToolDefinition its unchanged catalog definition
	 */
	public static function definition(array $row): ToolDefinition {
		return new ToolDefinition($row['name'], $row['module'], $row['operation'], $row['description'], $row['inputSchema'], $row['app'] ?? null, $row['grantAnyOf'] ?? null, $row['destructiveHint'] ?? false,
			requires: $row['requires'] ?? [], grantAllOf: $row['grantAllOf'] ?? [], meta: $row['meta'] ?? [], ui: $row['ui'] ?? null,
			descriptionHints: $row['descriptionHints'] ?? []);
	}
	/**
	 * @param int $maximum largest page a call may ask for
	 * @param int|null $default page size when the caller gives none; null to leave it unspecified
	 * @param string $description what the limit counts
	 * @return array<string,mixed> the schema of a page-size argument
	 */
	public static function limit(int $maximum, ?int $default, string $description): array {
		return ['type' => 'integer', 'minimum' => 1, 'maximum' => $maximum]
			+ ($default === null ? [] : ['default' => $default]) + ['description' => $description];
	}

	/**
	 * @param string $description what the offset skips
	 * @return array<string,mixed> the schema of a page-offset argument, from 0
	 */
	public static function offset(string $description): array {
		return ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => $description];
	}

	/**
	 * The `file` argument of the attachment tools, in the shape of the OpenAI file inputs (`openai/fileParams`):
	 * download_url and file_id required, mime_type and file_name optional, nothing else.
	 *
	 * @return array<string, mixed> the object schema of one attachment
	 */
	public static function attachment(): array {
		return ['type' => 'object', 'description' => ImportMessages::fileArgument(), 'properties' => [
			'download_url' => ['type' => 'string', 'minLength' => 1, 'maxLength' => \OCA\Mcp\Modules\Files\Importing\AttachmentReference::MAX_URL_BYTES, 'description' => ImportMessages::downloadUrl()],
			'file_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 512, 'description' => ImportMessages::fileId()],
			'mime_type' => ['type' => 'string', 'maxLength' => 255, 'description' => ImportMessages::mimeType()],
			'file_name' => ['type' => 'string', 'maxLength' => 1024, 'description' => ImportMessages::fileName()],
		], 'required' => ['download_url', 'file_id'], 'additionalProperties' => false];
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
