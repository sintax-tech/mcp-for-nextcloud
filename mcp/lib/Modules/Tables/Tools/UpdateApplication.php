<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Tools;

use OCA\Mcp\Mcp\Tools\{WriteTool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Tables\Applications\{ApplicationPreview, ApplicationWriter};
use OCA\Mcp\Modules\Tables\Presentation\ApplicationSchema;

/** Publishes the native Tables application tool. */
final class UpdateApplication implements WriteTool {
	/**
	 * @param ApplicationWriter $writer Confirmed native write.
	 * @param ApplicationPreview $plans Effect-free proposal.
	 */
	public function __construct(private ApplicationWriter $writer, private ApplicationPreview $plans) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition { return ApplicationSchema::definition(ApplicationSchema::UPDATE); }

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->writer->write($arguments, $context->userId, ApplicationSchema::UPDATE);
	}

	/** {@inheritDoc} */
	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->preview($arguments, $context->userId, ApplicationSchema::UPDATE);
	}
}
