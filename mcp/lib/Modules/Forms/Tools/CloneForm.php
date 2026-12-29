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
use OCA\Mcp\Modules\Forms\Cloning\CloneFormHandler;
use OCA\Mcp\Modules\Forms\Cloning\CloneFormPreview;
use OCA\Mcp\Modules\Forms\Cloning\CloneFlow;

/** Publishes the native Forms clone tool. */
final class CloneForm implements WriteTool {
	/**
	 * @param CloneFormHandler $handler Native write.
	 * @param CloneFormPreview $preview Inert proposal.
	 */
	public function __construct(private CloneFormHandler $handler, private CloneFormPreview $preview) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return FormsSchema::definition(CloneFlow::FORM);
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
