<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Hashing;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\ForbiddenException;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use Throwable;

/**
 * The file files_hash reads, behind the Files gate on the path and on every alias of its id.
 *
 * The path passes the Files scope, Guests external storage, the exclusion tags and the backup folder
 * ({@see FilesAccessGuard}) and the native read, like files_read. Then every alias of the file id in the actor's tree
 * must be a readable regular file that passes the same gate: a file reached through one clean path is refused while
 * another alias of it is excluded or outside the scope. A hidden, missing or unreadable file answers like a missing one;
 * only a visible, readable folder is refused as "not a file".
 *
 * {@see self::fresh()} decides again from the native state: the gate's caches (tags, ancestors, shares, scope) are
 * dropped first, so a tag or scope change made by another request while the content was read is seen.
 */
final class HashableFile {
	/** More aliases than this are refused instead of being checked one by one. */
	private const MAX_ALIASES = 50;

	/**
	 * @param FilesAccessGuard $guard Files scope, Guests external storage, exclusion tags and backups
	 */
	public function __construct(private FilesAccessGuard $guard) {
	}

	/**
	 * @param Folder $root the actor's root
	 * @param string $path normalized user-relative path
	 * @return File the file, admitted on every alias
	 * @throws ToolFailure not found for a hidden, missing or unreadable file or alias; not a file for a visible folder
	 * @throws PolicyUnavailable when the Files scope cannot be read
	 */
	public function get(Folder $root, string $path): File {
		$file = NodeAccess::requireFile($this->visible($root, $path));
		if (!$this->everyAliasAdmitted($root, $file)) {
			throw new ToolFailure(CommonMessages::notFound());
		}
		return $file;
	}

	/**
	 * The same admission as {@see self::get()}, after the gate forgot every cached decision.
	 *
	 * @param Folder $root the actor's root
	 * @param string $path normalized user-relative path
	 * @return File the file, admitted again on every alias from the current tags, scope and ancestors
	 * @throws ToolFailure not found for a hidden, missing or unreadable file or alias; not a file for a visible folder
	 * @throws PolicyUnavailable when the Files scope cannot be read
	 */
	public function fresh(Folder $root, string $path): File {
		$this->guard->clearCache();
		return $this->get($root, $path);
	}

	/**
	 * @param Folder $root the actor's root
	 * @param string $path normalized user-relative path
	 * @return Node the node at the path, inside the gate and readable
	 * @throws ToolFailure not found for a hidden, missing, unreadable or forbidden path, like a path that does not exist
	 * @throws PolicyUnavailable when the Files scope cannot be read
	 */
	private function visible(Folder $root, string $path): Node {
		try {
			return NodeAccess::get($root, $path, $this->guard);
		} catch (ToolFailure|NotFoundException|NotPermittedException|ForbiddenException) {
			throw new ToolFailure(CommonMessages::notFound());
		}
	}

	/**
	 * @param Folder $root the actor's root
	 * @param File $file the file resolved by path
	 * @return bool true only when every alias of its id is a visible, readable regular file inside the root
	 * @throws PolicyUnavailable when the Files scope cannot be read
	 */
	private function everyAliasAdmitted(Folder $root, File $file): bool {
		try {
			$id = (int)$file->getId();
			$aliases = $id > 0 ? $root->getById($id) : [];
			if ($aliases === [] || count($aliases) > self::MAX_ALIASES) {
				return false;
			}
			foreach ($aliases as $alias) {
				if (!$this->admitted($root, $alias, $id)) {
					return false;
				}
			}
			return true;
		} catch (PolicyUnavailable $error) {
			throw $error;
		} catch (Throwable) {
			return false;
		}
	}

	/**
	 * @param Folder $root the actor's root
	 * @param Node $alias one alias of the id
	 * @param int $id native file id
	 * @return bool whether this alias may be read
	 * @throws PolicyUnavailable when the Files scope cannot be read
	 */
	private function admitted(Folder $root, Node $alias, int $id): bool {
		return $alias instanceof File && (int)$alias->getId() === $id && $root->getRelativePath($alias->getPath()) !== null
			&& $alias->isReadable() && $this->guard->isVisible($alias);
	}
}
