<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notes\Checking;

use InvalidArgumentException;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Notes\Locating\NotesFolderResolver;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use Throwable;

/** Folder-fileId restriction of Notes only; Files remains an independent scope (decision D4). */
final class NoteScope {
	/**
	 * @param GrantPolicy $policy Current operation snapshot, never a scope stored in a credential.
	 * @param IRootFolder $files Native actor trees for the configured Notes root.
	 * @param NotesFolderResolver $folders Read-only native Notes settings resolution.
	 * @param VisibilityGuard $visibility Global exclusions, independent of the Files resource scope.
	 */
	public function __construct(private GrantPolicy $policy, private IRootFolder $files,
		private NotesFolderResolver $folders, private VisibilityGuard $visibility) {}

	/** @return string Single actor of the open policy operation. @throws PolicyUnavailable Without an actor. */
	public function actor(): string {
		return $this->policy->operationUser() ?? throw new PolicyUnavailable('No policy operation is open');
	}

	/** @param string|null $uid Explicit actor, otherwise the open operation. @return list<string>|null Notes selection. */
	public function items(?string $uid = null): ?array {
		return $this->policy->scopeItems($uid ?? $this->actor(), 'notes');
	}

	/** @param string $uid Native target account. @return Folder|null Existing configured root; never creates it. */
	public function root(string $uid): ?Folder {
		$user = $this->files->getUserFolder($uid);
		$path = ltrim(PathGuard::normalize($this->folders->path($uid)), '/');
		if ($path === '') { return $user; }
		if (!$user->nodeExists($path)) { return null; }
		$node = $user->get($path);
		return $node instanceof Folder ? $node : null;
	}

	/**
	 * A retained root must still belong to the current configured tree before it is used for lookup or creation.
	 * @param Folder $root Caller-held root or traversal container.
	 * @param bool $exact Whether the caller needs the Notes root itself rather than a category below it.
	 * @return void
	 */
	public function assertRoot(Folder $root, bool $exact = true): void {
		if ($this->items() === null) { return; }
		$current = $this->root($this->actor());
		if ($current === null || $current->getRelativePath($root->getPath()) === null
			|| ($exact && ($current->getPath() !== $root->getPath() || $current->getId() !== $root->getId()))) {
			throw new ToolFailure(CommonMessages::notFound());
		}
	}

	/** @param Node $node Candidate metadata. @return bool Global visibility without consulting Files scope. */
	public function visible(Node $node): bool {
		return $this->visibility->isVisible($node);
	}

	/**
	 * Rebuilds ancestry from current native metadata, stopping at the current Notes root. A selected parent outside
	 * that root cannot authorize anything. No path or category string is a persisted resource identity.
	 *
	 * @param Node $node Note or destination folder in the actor's mounted tree.
	 * @param string|null $uid Explicit actor or the operation actor.
	 * @return bool Whether the Notes restriction permits this node.
	 * @throws PolicyUnavailable When the operation's policy cannot be read.
	 */
	public function allows(Node $node, ?string $uid = null): bool {
		$items = $this->items($uid);
		if ($items === null) { return true; }
		if ($items === []) { return false; }
		try {
			$root = $this->root($uid ?? $this->actor());
			if ($root === null || !$node->isReadable() || !$this->visible($node)
				|| $root->getRelativePath($node->getPath()) === null) { return false; }
			$current = $node instanceof File ? $node->getParent() : $node;
			$seen = [];
			$allowed = false;
			while ($current instanceof Folder) {
				$id = (string)$current->getId();
				$path = $current->getPath();
				if (!(new DecimalIdentity())->accepts($id) || isset($seen[$id . ':' . $path])
					|| !$current->isReadable() || !$this->visible($current)
					|| $root->getRelativePath($path) === null) { return false; }
				$seen[$id . ':' . $path] = true;
				$allowed = $allowed || in_array($id, $items, true);
				if ($path === $root->getPath()) { return $id === (string)$root->getId() && $allowed; }
				$current = $current->getParent();
			}
		} catch (PolicyUnavailable $error) { throw $error;
		} catch (Throwable) { return false; }
		return false;
	}

	/** @param Node $node Target note or folder. @param string|null $uid Actor. @return void Generic refusal only. */
	public function assertAllowed(Node $node, ?string $uid = null): void {
		if (!$this->allows($node, $uid)) { throw new ToolFailure(CommonMessages::notFound()); }
	}

	/**
	 * Admit the deepest existing destination ancestor before any mkdir, collision lookup or confirmation. Missing
	 * categories are permitted only below a selected real folder; an absent root cannot be auto-enrolled.
	 *
	 * @param string $uid Authenticated actor.
	 * @param string $category Notes-relative destination, including a possibly absent suffix.
	 * @return void
	 * @throws ToolFailure Generic not-found when the destination is outside the Notes scope.
	 */
	public function destination(string $uid, string $category): void {
		if ($this->items($uid) === null) { return; }
		try { $segments = PathGuard::segments(PathGuard::normalize($category));
		} catch (InvalidArgumentException) { throw new InvalidArgumentException('Invalid argument: category'); }
		$folder = $this->root($uid);
		if ($folder === null) { throw new ToolFailure(CommonMessages::notFound()); }
		foreach ($segments as $segment) {
			if (!$this->visible($folder) || !$folder->isReadable()) { throw new ToolFailure(CommonMessages::notFound()); }
			if (!$folder->nodeExists($segment)) { break; }
			$next = $folder->get($segment);
			if (!$next instanceof Folder) { throw new ToolFailure(CommonMessages::notFound()); }
			$folder = $next;
		}
		$this->assertAllowed($folder, $uid);
	}
}
