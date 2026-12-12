<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\Text\VisibleText;
use OCP\Files\Folder;
use OCP\Files\Node;

/**
 * Formats directory entries with relative paths, file metadata, actor access details and the actor's own favorite
 * state (true, false, or null when Nextcloud cannot tell: unknown is never reported as false).
 */
final class FileEntry {
	/**
	 * @param NodeAccessInfo $accessInfo node access metadata formatter
	 * @param FavoriteSet $favorites the actor's own favorites, read natively
	 */
	public function __construct(
		private NodeAccessInfo $accessInfo,
		private FavoriteSet $favorites,
	) {
	}

	/**
	 * @param Folder $root the user's folder
	 * @param string $userId authenticated user
	 * @param Node $node entry to describe
	 * @return array{name:string, path:string, isDir:bool, size:int, mtime:string, contentType:string, access:array<string, mixed>, favorite:bool|null}
	 */
	public function describe(Folder $root, string $userId, Node $node): array {
		$isDir = NodeAccess::isFolder($node);
		$path = $root->getRelativePath($node->getPath()) ?? '';
		return [
			'name' => VisibleText::markControls($node->getName()),
			'path' => $path,
			'isDir' => $isDir,
			'size' => $isDir ? 0 : (int)$node->getSize(),
			'mtime' => gmdate('D, d M Y H:i:s \G\M\T', (int)$node->getMTime()),
			'contentType' => $isDir ? 'httpd/unix-directory' : (string)$node->getMimetype(),
			'access' => $this->accessInfo->describe($node, $userId),
			'favorite' => $this->favorites->isFavorite($userId, (int)$node->getId()),
		] + VisibleText::displayPath($path);
	}
}
