<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Platform\Text\VisibleText;
use OCP\Files\Folder;
use OCA\Mcp\Modules\Files\Presentation\FilesBrowserResult;
use OCA\Mcp\Modules\Files\Reorganization\TreeWalk;
use OCA\Mcp\Modules\Files\FilesCallContext;

/** Runs the operation that reads a bounded directory tree inside the actor view. */
final class TreeFilesHandler {
	/**
	 * @param FilesCallContext $context actor-root admission and node-access mapping
	 * @param TreeWalk $walk guarded breadth-first directory walk
	 */
	public function __construct(
		private FilesCallContext $context,
		private TreeWalk $walk,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> textual tree and structured browser entries
	 */
	public function handle(array $arguments, string $userId): array {
		return $this->context->run($userId, function (Folder $root) use ($arguments, $userId): array {
			$tree = $this->walk->tree($root, $userId, $arguments['path'], $arguments['depth'], $arguments['limit']);
			$displayPath = VisibleText::displayPath($tree['path']);
			$entries = $tree['entries'];
			$tree['entries'] = FilesBrowserResult::textEntries($entries);
			return FilesBrowserResult::render($tree + $displayPath, $entries, ['kind' => 'tree', 'path' => $tree['path'], 'truncated' => $tree['truncated']] + $displayPath);
		});
	}
}
