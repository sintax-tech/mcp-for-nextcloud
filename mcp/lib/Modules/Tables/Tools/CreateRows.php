<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Tools;

use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Tables\Creation\{CreateRowsHandler, CreateRowsPlan, CreateRowsPreview, CreateRowsRequest};
use OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities;
use OCA\Mcp\Modules\Tables\Presentation\{RowBatchMessages, TablesSchema};

/** Creates a list of rows in one table or view of Nextcloud Tables. */
final class CreateRows implements WriteTool {
	/** @param CreateRowsHandler $handler confirmed creations @param CreateRowsPreview $preview read-only plan */
	public function __construct(private CreateRowsHandler $handler, private CreateRowsPreview $preview) {
	}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return TablesSchema::definition(CreateRowsPlan::TOOL, RowBatchMessages::TOOL, CreateRowsRequest::properties(), 'create',
			[CreateRowsRequest::ROWS], requires: [TablesWriteCapabilities::ROW_BATCH]);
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
