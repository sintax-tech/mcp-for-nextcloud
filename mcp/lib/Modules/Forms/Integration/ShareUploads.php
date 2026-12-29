<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Forms\Helper\FilePathHelper;
use OCA\Mcp\Access\ResourceScope\EffectiveProtection;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Presentation\ShareMessages;
use OCP\Constants;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Share\IManager;

/** Checks the upload-folder side effects the native ACL controller may perform. */
class ShareUploads {
	/**
	 * @param IRootFolder $roots Owner's Files root for resolving the exact results upload destination.
	 * @param IManager $filesShares Authoritative Files shares.
	 * @param VisibilityGuard $visibility Folder exposure rules for exclusion tags.
	 * @param EffectiveProtection $protection Resource scope and visibility of the destination.
	 */
	public function __construct(private IRootFolder $roots, private IManager $filesShares, private VisibilityGuard $visibility,
		private EffectiveProtection $protection) {}

	/**
	 * @param array<string,mixed> $state Owner-authorized native form and dependency resolver.
	 * @param array{shareType:int,shareWith:string} $recipient The exact ACL recipient.
	 * @param bool $results Whether the final ACL allows results, causing a native folder share attempt.
	 * @param bool $readback Whether the native call has already run.
	 * @return array Native folder identities and exact matching Files shares for plan state or readback.
	 */
	public function inspect(array $state, array $recipient, bool $results, bool $readback = false): array {
		$form = $state['form'];
		$actor = $form->getOwnerId();
		$paths = ($state['get'])(FilePathHelper::class);
		$matched = [];
		foreach ($paths->getAllFormFoldersById($form->getId(), $actor) as $folder) {
			$ids = [];
			foreach ($this->filesShares->getSharesBy($actor, $recipient['shareType'], $folder, false, -1) as $share) {
				if ($share->getSharedWith() === $recipient['shareWith']
					&& (!$results || ($share->getPermissions() & Constants::PERMISSION_READ) !== 0)) {
					$ids[] = (string)$share->getId();
				}
			}
			sort($ids, SORT_STRING);
			$matched[$folder->getId()] = $ids;
		}
		ksort($matched, SORT_NUMERIC);
		if (!$results) {
			return ['parent' => null, 'target' => null, 'matches' => $matched];
		}

		$root = $this->roots->getUserFolder($actor);
		$path = $paths->getFormUploadedFilesFolderPath($form);
		$target = $this->find($root, $path);
		$targetId = $target instanceof Folder ? $target->getId() : null;
		if ($readback || ($targetId !== null && !empty($matched[$targetId]))) {
			return ['parent' => null, 'target' => $targetId, 'matches' => $matched];
		}

		// Native Forms retries the folder share on any update that retains results.
		if (!$this->visibility->isConfigurationValid()) {
			throw new ToolFailure(ShareMessages::uploads());
		}
		if ($this->visibility->getHiddenTagIds() !== []) {
			throw new ToolFailure(ShareMessages::uploadExclusion());
		}
		$parent = $this->find($root, dirname($path));
		foreach ([$parent, $target] as $node) {
			if ($node !== null) {
				$this->assertOwnedFolder($node, $actor);
			}
		}
		if (array_diff(array_keys($matched), [$targetId]) !== []
			|| $this->protection->of($actor, $target ?? $parent ?? $root) !== EffectiveProtection::REACHABLE) {
			throw new ToolFailure(ShareMessages::uploads());
		}
		return ['parent' => $parent?->getId(), 'target' => $targetId, 'matches' => $matched];
	}

	/**
	 * @param Folder $root Owner's Files root.
	 * @param string $path Relative native upload folder path.
	 * @return Node|null Existing destination node, or no node at that path.
	 */
	private function find(Folder $root, string $path): ?Node {
		try {
			return $root->get($path);
		} catch (NotFoundException) {
			return null;
		}
	}

	/**
	 * @param object $node Existing path resolved from the native upload folder name.
	 * @param string $actor Owner's exact user ID.
	 * @return void Refuses paths that native Forms could displace or share outside the owner's storage.
	 */
	private function assertOwnedFolder(object $node, string $actor): void {
		if (!$node instanceof Folder || $node->isShared() || $node->isMounted() || $node->getOwner()?->getUID() !== $actor) {
			throw new ToolFailure(ShareMessages::uploads());
		}
	}
}
