<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tools;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Files\Favoriting\SetFavoriteHandler;
use OCA\Mcp\Modules\Files\Favoriting\SetFavoritePreview;
use OCA\Mcp\Modules\Files\Presentation\FavoriteMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;

/** Publishes an explicit true/false personal favorite change behind its own opt-in grant and confirmed plan. */
final class SetFavorite implements WriteTool {
	/** @param SetFavoriteHandler $handler the one confirmed attempt @param SetFavoritePreview $preview effect-free plan */
	public function __construct(private SetFavoriteHandler $handler, private SetFavoritePreview $preview) {}

	/** @return ToolDefinition personal files.favorites write, denied by default */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_set_favorite', 'module' => 'files', 'operation' => 'favorites',
			'description' => FavoriteMessages::setFavoriteTool(), 'inputSchema' => FilesSchema::schema([
				'path' => ['type' => 'string', 'minLength' => 1, 'description' => FilesMessages::path()],
				'favorite' => ['type' => 'boolean', 'description' => FavoriteMessages::favorite()],
				PlanState::ARGUMENT => PlanState::property(),
			], ['path', 'favorite'])]);
	}

	/** @param array<string,mixed> $arguments confirmed validated arguments @param ToolContext $context actor @return array<string,mixed> JSON receipt */
	public function execute(array $arguments, ToolContext $context): array {
		return ToolResult::json($this->handler->handle($arguments, $context->userId));
	}

	/** @param array<string,mixed> $arguments validated arguments @param ToolContext $context actor @return array<string,mixed> signed preview */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->preview->plan($arguments, $context->userId);
	}
}
