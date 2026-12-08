<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCP\Files\Folder;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Creation\FileCreation;

/** Runs the operation that creates a file from an upload link inside the actor view. */
final class UploadFileAction {
	/**
	 * @param FilesCallContext $context actor-root admission and node-access mapping
	 * @param ?FileCreation $creation optional inline and upload file creation service
	 * @param ?FileImport $import optional server-side download of an attached file
	 */
	public function __construct(
		private FilesCallContext $context,
		private ?FileCreation $creation = null,
		private ?FileImport $import = null,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> unchanged tool result
	 */
	public function handle(array $arguments, string $userId): array {
		$confirmed = (bool)($arguments['confirm_shared'] ?? false);
		$file = isset($arguments['file']) && is_array($arguments['file']) ? $arguments['file'] : null;
		return $this->context->run($userId, fn (Folder $root): array => ToolResult::json((new UploadFileHandler(($this->creation ?? throw new \LogicException('FileCreation is not wired')), $this->import))->execute($root, $userId, $arguments['path'], $arguments['size'] ?? null, $confirmed, $file)));
	}
}
