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
use OCA\Mcp\Modules\Forms\Deletion\DeleteFormHandler;
use OCA\Mcp\Modules\Forms\Deletion\DeleteFormPreview;
use OCA\Mcp\Modules\Forms\Deletion\DeleteFormFlow;

/** Publishes the native Forms deletion tool. */
final class DeleteForm implements WriteTool {
	/**
	 * @param DeleteFormHandler $handler Native write.
	 * @param DeleteFormPreview $preview Inert proposal.
	 */
	public function __construct(private DeleteFormHandler $handler, private DeleteFormPreview $preview) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return FormsSchema::definition(DeleteFormFlow::TOOL);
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
