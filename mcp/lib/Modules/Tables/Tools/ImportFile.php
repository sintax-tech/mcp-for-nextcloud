<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Tools;

use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};
use OCA\Mcp\Modules\Tables\Importing\{ImportFileHandler, ImportFilePreview};
use OCA\Mcp\Modules\Tables\Presentation\ImportSchema;
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/** Adds the rows of a CSV or XLSX file to one table of Nextcloud Tables. */
final class ImportFile implements WriteTool {
	/** @param ImportFileHandler $handler confirmed import @param ImportFilePreview $preview read-only plan */
	public function __construct(private ImportFileHandler $handler, private ImportFilePreview $preview) {
	}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition {
		return ImportSchema::definition();
	}

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return NodeAccess::run(fn (): array => $this->handler->handle($arguments, $context->userId));
	}

	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array {
		return NodeAccess::run(fn (): array => $this->preview->preview($arguments, $context->userId));
	}
}
