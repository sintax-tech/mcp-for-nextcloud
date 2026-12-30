<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Moving;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCP\Files\Folder;
use OCA\Mcp\Modules\Files\Reorganization\Reorganization;
use OCA\Mcp\Modules\Files\FilesCallContext;

/** Runs the operation that moves a node through reorganization guards inside the actor view. */
final class MoveFileHandler {
	/**
	 * @param FilesCallContext $context actor-root admission and node-access mapping
	 * @param Reorganization $reorganization guarded folder, copy and move operations
	 */
	public function __construct(
		private FilesCallContext $context,
		private Reorganization $reorganization,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> unchanged tool result
	 */
	public function handle(array $arguments, string $userId): array {
		$confirmed = (bool)($arguments['confirm_shared'] ?? false);
		return $this->context->run($userId, function (Folder $root) use ($arguments, $userId, $confirmed): array {
			$outcome = $this->reorganization->move($root, $userId, $arguments['from'], $arguments['to'], $arguments['etag'] ?? null, $confirmed, $arguments[PlanState::ARGUMENT] ?? null);
			return ToolResult::json($outcome) + (($outcome['success'] ?? true) === false ? ['isError' => true] : []);
		});
	}
}
