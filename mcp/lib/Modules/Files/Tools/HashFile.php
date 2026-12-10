<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tools;

use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Files\Hashing\FileDigests;
use OCA\Mcp\Modules\Files\Hashing\HashFileHandler;
use OCA\Mcp\Modules\Files\Presentation\FilesSchema;
use OCA\Mcp\Modules\Files\Presentation\HashingMessages;

/** Publishes files_hash and delegates to the component that returns the md5 and/or sha256 of a visible file. */
final class HashFile implements Tool {
	/**
	 * @param HashFileHandler $handler executor that resolves the file through every alias and returns its hashes
	 */
	public function __construct(private HashFileHandler $handler) {
	}

	/** @return ToolDefinition static definition of files_hash under the existing files.read grant */
	public static function definition(): ToolDefinition {
		$path = ['type' => 'string', 'minLength' => 1, 'description' => HashingMessages::path()];
		$algorithms = ['type' => 'array', 'items' => ['type' => 'string', 'enum' => FileDigests::ALGORITHMS],
			'minItems' => 1, 'maxItems' => count(FileDigests::ALGORITHMS), 'uniqueItems' => true, 'default' => FileDigests::ALGORITHMS, 'description' => HashingMessages::algorithms()];
		return FilesSchema::definition(['name' => 'files_hash', 'module' => 'files', 'operation' => 'read',
			'description' => HashingMessages::hashTool(),
			'inputSchema' => FilesSchema::schema(['path' => $path, 'algorithms' => $algorithms], ['path'])]);
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param ToolContext $context authenticated invocation
	 * @return array<string,mixed> the hashes of the file
	 */
	public function execute(array $arguments, ToolContext $context): array {
		return $this->handler->handle($arguments, $context->userId);
	}
}
