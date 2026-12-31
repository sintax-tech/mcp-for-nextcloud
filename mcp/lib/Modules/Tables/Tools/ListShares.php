<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Tools;

use OCA\Mcp\Mcp\Tools\{Tool, ToolContext, ToolDefinition};
use OCA\Mcp\Modules\Tables\Presentation\NodeShareSchema;
use OCA\Mcp\Modules\Tables\Reading\ListSharesHandler;

/** Publishes the direct Tables share directory. */
final class ListShares implements Tool {
	/** @param ListSharesHandler $handler Scoped read. */
	public function __construct(private ListSharesHandler $handler) {}

	/** {@inheritDoc} */
	public static function definition(): ToolDefinition { return NodeShareSchema::definition(false); }

	/** {@inheritDoc} */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}
}
