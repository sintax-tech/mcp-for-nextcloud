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
use OCA\Mcp\Modules\Forms\Exporting\ExportSubmissionsHandler;
use OCA\Mcp\Modules\Forms\Exporting\ExportSubmissionsPreview;
use OCA\Mcp\Modules\Forms\Exporting\ExportSubmissionsFlow;

/** Publishes the confirmed Forms export tool. */
final class ExportSubmissions implements WriteTool {
	/**
	 * @param ExportSubmissionsHandler $handler Native write.
	 * @param ExportSubmissionsPreview $preview Inert proposal.
	 */
	public function __construct(private ExportSubmissionsHandler $handler, private ExportSubmissionsPreview $preview) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return FormsSchema::definition(ExportSubmissionsFlow::TOOL);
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
