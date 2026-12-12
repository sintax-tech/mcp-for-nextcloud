<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Routines\Tools;

use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Routines\MyDay\MyDayHandler;
use OCA\Mcp\Modules\Routines\Presentation\MyDaySchema;

/** routines_my_day: bounded read-only summary of today across Calendar, Tasks, Mail and Talk. */
final class MyDay implements Tool {
	public function __construct(private MyDayHandler $handler) {
	}

	public static function definition(): ToolDefinition {
		return MyDaySchema::definition();
	}

	/**
	 * @param array<string, mixed> $arguments validated empty object
	 * @param ToolContext $context authenticated caller
	 * @return array<string, mixed> MCP result
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($context->userId, $context->chatApps);
	}
}
