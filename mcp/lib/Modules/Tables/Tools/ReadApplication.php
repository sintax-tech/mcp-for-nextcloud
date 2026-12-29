<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Tools;

use OCA\Mcp\Mcp\Tools\{Tool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Tables\Applications\ApplicationReader;
use OCA\Mcp\Modules\Tables\Presentation\ApplicationSchema;

/** Publishes the native Tables application tool. */
final class ReadApplication implements Tool {
	/** @param ApplicationReader $reader Authorized application reads. */
	public function __construct(private ApplicationReader $reader) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition { return ApplicationSchema::definition(ApplicationSchema::READ); }

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->reader->read($arguments['application_id'], $context->userId);
	}

}
