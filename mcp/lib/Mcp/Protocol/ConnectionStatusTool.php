<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Protocol;

use OCA\Mcp\Mcp\Apps\{ChatAppResources, ToolUi};
use OCA\Mcp\Mcp\Tools\{ToolDefinition, ToolPresentation};

/** Built-in connection diagnostic with a static MCP App view and a text response. */
final class ConnectionStatusTool {
	public const NAME = 'mcp_status';

	/** @return ToolDefinition the built-in diagnostic declaration, with no user data or grant operation beyond read */
	public static function definition(): ToolDefinition {
		return new ToolDefinition(
			self::NAME,
			'mcp',
			'read',
			'Reports whether the MCP diagnostic endpoint is running; does not access user data.',
			['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
			ui: new ToolUi(ChatAppResources::STATUS_URI, ['model', 'app']),
		);
	}

	/**
	 * @param bool $chatApps whether this request can use chat views
	 * @return array<string, mixed> tool shape returned in tools/list
	 */
	public static function present(bool $chatApps): array {
		$definition = self::definition();
		ToolUi::validate($definition->toArray());
		return [
			'name' => $definition->name,
			'title' => ToolPresentation::title($definition->name),
			'description' => $definition->description,
			'inputSchema' => $definition->inputSchema,
			'annotations' => ToolPresentation::annotations($definition->name, $definition->operation),
		] + ($chatApps ? ['_meta' => $definition->ui->metadata()] : []);
	}

	/** @return array{content:list<array{type:string, text:string}>} response available to every compatible MCP client */
	public static function result(): array {
		return ['content' => [['type' => 'text', 'text' => 'MCP endpoint available']]];
	}
}
