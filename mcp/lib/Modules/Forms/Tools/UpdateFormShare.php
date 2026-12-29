<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Tools;

use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Forms\Presentation\FormsSchema;
use OCA\Mcp\Modules\Forms\Sharing\UpdateFormShareHandler;
use OCA\Mcp\Modules\Forms\Sharing\UpdateFormSharePreview;
use OCA\Mcp\Modules\Forms\Sharing\ShareFlow;

/** Publishes the closed Forms sharing operation. */
final class UpdateFormShare implements WriteTool {
	/** @param UpdateFormShareHandler $handler Native write. @param UpdateFormSharePreview $preview Inert preview. */
	public function __construct(private UpdateFormShareHandler $handler, private UpdateFormSharePreview $preview) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return FormsSchema::definition(ShareFlow::UPDATE);
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}

	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->preview->preview($arguments, $context->userId);
	}
}
