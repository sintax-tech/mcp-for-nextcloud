<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Locating;
use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCA\Mcp\Modules\Talk\{Failures\FileAccessException, Presentation\Messages};
use InvalidArgumentException;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use Throwable;

/**
 * Resolves the file a user wants to attach, always inside that user's own folder.
 *
 * The path is checked before any filesystem access, so a traversal attempt never reaches storage, and a node the
 * user cannot share is reported exactly like a node that does not exist: the module must not reveal paths.
 */
class UserFileResolver {
	/**
	 * Keeps the native user-folder lookup and existing Files policy checks.
	 * @param IRootFolder $rootFolder native root folder used to find the caller's files
	 * @param \OCA\Mcp\Access\Visibility\VisibilityGuard $visibilityGuard existing Files scope and visibility checks
	 * @param \OCA\Mcp\Access\Visibility\OutputReferenceFilter $references existing resource reference policy
	 */
	public function __construct(
		private IRootFolder $rootFolder,
		private \OCA\Mcp\Access\Visibility\VisibilityGuard $visibilityGuard,
		private \OCA\Mcp\Access\Visibility\OutputReferenceFilter $references,
	) {}

	/**
	 * The shareable file at the given path, relative to the user's own folder.
	 *
	 * @param string $userId Authenticated user, the only user whose files are reachable
	 * @param string $path Path relative to the user folder, with or without a leading slash
	 * @return File The file, guaranteed to be a file the user may read and share
	 * @throws InvalidArgumentException When the path is empty, malformed or tries to escape the user folder
	 * @throws FileAccessException When the file is missing, is a folder or cannot be shared
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable When the user's Files scope cannot be read, before any lookup
	 */
	public function resolveShareableFile(string $userId, string $path): File {
		$cleanPath = $this->assertUsablePath($path);
		// Before the lookup: an unreadable Files scope is the same 503 for a file that exists and one that does not.
		$this->references->assertAvailable($userId);

		try {
			$node = $this->rootFolder->getUserFolder($userId)->get($cleanPath);
		} catch (Throwable $e) {
			// A missing node, a denied one and a broken backend are the same answer to the caller.
			throw new FileAccessException(Messages::fileNotFound(), $e);
		}

		if (!$node instanceof File
			|| !$node->isReadable()
			|| !DownloadPermission::allows($node)
			|| ($node->getPermissions() & Constants::PERMISSION_SHARE) !== Constants::PERMISSION_SHARE
			|| !$this->visibilityGuard->isVisible($node)
			// Every alias of the file in the user's tree, by the rule talk_read_messages applies to the attachment
			// this share becomes: a clean path must not publish a file the reading would then hide.
			|| !$this->references->allowsUserNode($userId, $node)) {
			throw new FileAccessException(Messages::fileNotFound());
		}

		return $node;
	}

	/**
	 * Normalizes the path and refuses anything that is not a plain relative path inside the user folder.
	 *
	 * @param string $path Path as received from the client
	 * @return string The path without leading, trailing or duplicated slashes
	 * @throws InvalidArgumentException When the path is empty, has a null byte, a backslash or a relative segment
	 */
	private function assertUsablePath(string $path): string {
		// Only a path made of nothing but spaces is refused here. The path itself is never trimmed, because a file
		// name may legitimately end with a space.
		if (trim($path) === '' || str_contains($path, "\0") || str_contains($path, '\\')) {
			throw new InvalidArgumentException(Messages::invalidPath());
		}

		$segments = [];
		foreach (explode('/', $path) as $segment) {
			if ($segment === '') {
				continue;
			}
			if ($segment === '.' || $segment === '..') {
				throw new InvalidArgumentException(Messages::invalidPath());
			}
			$segments[] = $segment;
		}

		if ($segments === []) {
			throw new InvalidArgumentException(Messages::invalidPath());
		}

		return implode('/', $segments);
	}
}
