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
use OCA\Mcp\Modules\Forms\Sharing\CreateFormLinkHandler;
use OCA\Mcp\Modules\Forms\Sharing\CreateFormLinkPreview;
use OCA\Mcp\Modules\Forms\Sharing\LinkFlow;

/** Publishes the closed Forms public link tool. */
final class CreateFormLink implements WriteTool {
	/**
	 * @param CreateFormLinkHandler $handler Native write.
	 * @param CreateFormLinkPreview $preview Inert proposal.
	 */
	public function __construct(private CreateFormLinkHandler $handler, private CreateFormLinkPreview $preview) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return FormsSchema::definition(LinkFlow::CREATE);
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
