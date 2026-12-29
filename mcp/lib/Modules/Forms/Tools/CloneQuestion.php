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
use OCA\Mcp\Modules\Forms\Cloning\CloneQuestionHandler;
use OCA\Mcp\Modules\Forms\Cloning\CloneQuestionPreview;
use OCA\Mcp\Modules\Forms\Cloning\CloneFlow;

/** Publishes the native Forms clone tool. */
final class CloneQuestion implements WriteTool {
	/**
	 * @param CloneQuestionHandler $handler Native write.
	 * @param CloneQuestionPreview $preview Inert proposal.
	 */
	public function __construct(private CloneQuestionHandler $handler, private CloneQuestionPreview $preview) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return FormsSchema::definition(CloneFlow::QUESTION);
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
