<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tools;

use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Files\Presentation\FavoriteMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Modules\Files\Reading\ListFavoritesHandler;

/** Publishes files_list_favorites and delegates to the component that pages the actor's own favorites. */
final class ListFavorites implements Tool {
	/**
	 * @param ListFavoritesHandler $handler executor that reads the actor's favorites natively and filters them
	 */
	public function __construct(private ListFavoritesHandler $handler) {
	}

	/** @return ToolDefinition static definition, under the existing files.read grant */
	public static function definition(): ToolDefinition {
		return FilesSchema::definition(['name' => 'files_list_favorites', 'module' => 'files', 'operation' => 'read',
			'description' => FavoriteMessages::listFavoritesTool(),
			'inputSchema' => FilesSchema::schema([
				'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => ListFavoritesHandler::MAX_LIMIT,
					'default' => ListFavoritesHandler::DEFAULT_LIMIT, 'description' => FavoriteMessages::limit()],
				'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => FavoriteMessages::offset()],
			])]);
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string,mixed> one page of the actor's favorites
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}
}
