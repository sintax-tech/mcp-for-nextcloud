<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCP\Files\Folder;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCP\Files\Node;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\Modules\Files\Presentation\FilesBrowserResult;
use OCA\Mcp\Modules\Files\FilesCallContext;

/** Runs the operation that lists directory entries and their access metadata inside the actor view. */
final class ListFilesHandler {
	/**
	 * @param FilesCallContext $context actor-root admission and node-access mapping
	 * @param FileEntry $entries node listing entry formatter
	 * @param ?FilesAccessGuard $visibilityGuard optional resource-scope admission guard
	 */
	public function __construct(
		private FilesCallContext $context,
		private FileEntry $entries,
		private ?FilesAccessGuard $visibilityGuard = null,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> textual listing and structured browser page
	 */
	public function handle(array $arguments, string $userId): array {
		return $this->context->run($userId, fn (Folder $root): array => $this->list(
			$root, $userId, PathGuard::normalize($arguments['path']), $arguments['limit'] ?? null, $arguments['offset'] ?? 0,
		));
	}

	/**
	 * @param Folder $root actor folder used to resolve relative paths
	 * @param string $userId authenticated actor identifier
	 * @param string $path normalized user-relative folder path
	 * @param int|null $limit requested page size; null keeps the complete legacy text
	 * @param int $offset number of visible entries to skip when a limit is supplied
	 * @return array<string,mixed> textual listing and structured browser page
	 */
	private function list(Folder $root, string $userId, string $path, ?int $limit, int $offset): array {
		// With a Files scope that does not hold the root, "/" lists the selected folders at their real paths: the
		// folders above them are never listed.
		$listing = $path === '/' ? $this->visibilityGuard?->scopeRoots($root) : null;
		if ($listing === null) {
			$folder = NodeAccess::get($root, $path, $this->visibilityGuard);
			if (!$folder instanceof Folder) {
				throw new ToolFailure(FilesMessages::notAFolder());
			}
			$listing = $folder->getDirectoryListing();
		}
		if ($this->visibilityGuard !== null) {
			$listing = $this->visibilityGuard->filter($listing);
		}
		if ($limit === null) {
			// Preserve the original textual order, including storage order for equal names.
			usort($listing, static fn (Node $a, Node $b): int => [NodeAccess::isFolder($b), $a->getName()] <=> [NodeAccess::isFolder($a), $b->getName()]);
			return ToolResult::json(array_map(fn (Node $node) => $this->entries->describe($root, $userId, $node), $listing));
		}
		$order = [];
		foreach ($listing as $key => $node) {
			if ($node->isReadable()) {
				$order[$key] = [!NodeAccess::isFolder($node), $node->getName(), (int)$node->getId(), $node->getPath()];
			}
		}
		uasort($order, static fn (array $a, array $b): int => ($a[0] <=> $b[0])
			?: strcmp($a[1], $b[1]) ?: ($a[2] <=> $b[2]) ?: strcmp($a[3], $b[3]));
		$page = [];
		foreach (array_slice($order, $offset, $limit, true) as $key => [, , $id]) {
			$page[] = $this->entries->describe($root, $userId, $listing[$key]) + ['id' => $id];
		}
		$hasMore = count($order) - $offset > count($page);
		$position = [
			'path' => $path,
			'offset' => $offset,
			'limit' => $limit,
		] + VisibleText::displayPath($path);
		$continuation = [
			'hasMore' => $hasMore,
			'nextOffset' => $hasMore ? $offset + count($page) : null,
		];
		return FilesBrowserResult::render(
			$position + ['entries' => FilesBrowserResult::textEntries($page)] + $continuation,
			$page,
			['kind' => 'folder'] + $position + $continuation,
		);
	}
}
