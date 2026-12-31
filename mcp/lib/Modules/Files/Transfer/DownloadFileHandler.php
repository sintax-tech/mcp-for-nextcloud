<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Transfer;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Platform\FileAccess\InlineTransferLimit;

/** Runs files_download: the file as an MCP embedded resource, preceded by its path, size, ETag, type and SHA-256. */
final class DownloadFileHandler {
	/**
	 * @param FileSender $sender the bounded reader of one visible file
	 * @param InlineTransferLimit $limit the size limit of a file inside an answer
	 */
	public function __construct(private FileSender $sender, private InlineTransferLimit $limit) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array{content: list<array<string, mixed>>} the metadata and the embedded resource
	 */
	public function handle(array $arguments, string $userId): array {
		$file = $this->sender->read($userId, (string)$arguments['path'], $this->limit->bytes());
		$uri = 'nc://files' . implode('/', array_map('rawurlencode', explode('/', $file['path'])));
		return ToolResult::resource($uri, $file['mimeType'], $file['bytes'], array_diff_key($file, ['bytes' => true]));
	}
}
