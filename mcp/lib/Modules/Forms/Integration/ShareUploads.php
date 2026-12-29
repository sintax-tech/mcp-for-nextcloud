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
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Share\IManager;

/** Checks the upload-folder side effects the native ACL controller may perform. */
class ShareUploads {
	public function __construct(private IRootFolder $roots, private IManager $filesShares, private VisibilityGuard $visibility,
		private EffectiveProtection $protection) {}

	/** @return array Native folder identities and exact matching Files shares, for plan state or readback. */
	public function inspect(array $state, array $recipient, bool $granting): array {
		$form = $state['form'];
		$actor = $form->getOwnerId();
		$paths = ($state['get'])(FilePathHelper::class);
		$root = $this->roots->getUserFolder($actor);
		$path = $paths->getFormUploadedFilesFolderPath($form);
		$parent = $this->folder($root, dirname($path), $actor);
		$target = $this->folder($root, $path, $actor);
		if ($granting && (!$this->visibility->isConfigurationValid() || $this->visibility->getHiddenTagIds() !== []
			|| $this->protection->of($actor, $target ?? $parent ?? $root) !== EffectiveProtection::REACHABLE)) {
			throw new ToolFailure(ShareMessages::uploads());
		}
		$matched = [];
		foreach ($paths->getAllFormFoldersById($form->getId(), $actor) as $folder) {
			$this->assertOwnedFolder($folder, $actor);
			if ($granting && $target?->getId() !== $folder->getId()) {
				throw new ToolFailure(ShareMessages::uploads());
			}
			$ids = [];
			foreach ($this->filesShares->getSharesBy($actor, $recipient['shareType'], $folder, false, -1) as $share) {
				if ($share->getSharedWith() === $recipient['shareWith']) {
					$ids[] = (string)$share->getId();
				}
			}
			sort($ids, SORT_STRING);
			$matched[$folder->getId()] = $ids;
		}
		ksort($matched, SORT_NUMERIC);
		return ['parent' => $parent?->getId(), 'target' => $target?->getId(), 'matches' => $matched];
	}

	/** @return Folder|null Existing verified local folder, or an absent node. */
	private function folder(Folder $root, string $path, string $actor): ?Folder {
		try {
			$node = $root->get($path);
		} catch (NotFoundException) {
			return null;
		}
		$this->assertOwnedFolder($node, $actor);
		return $node;
	}

	/** @return void Refuses paths that native Forms could displace or share outside the owner's storage. */
	private function assertOwnedFolder(object $node, string $actor): void {
		if (!$node instanceof Folder || $node->isShared() || $node->isMounted() || $node->getOwner()?->getUID() !== $actor) {
			throw new ToolFailure(ShareMessages::uploads());
		}
	}
}
