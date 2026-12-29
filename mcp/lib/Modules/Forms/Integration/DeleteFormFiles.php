<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Forms\Constants;
use OCA\Mcp\Access\ResourceScope\EffectiveProtection;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Presentation\DeleteFormMessages;
use OCA\Mcp\Platform\FileAccess\{DestinationAbsence, ExclusiveLocking};
use OCP\Files\{Folder, IRootFolder, Node};
use OCP\IConfig;
use OCP\Lock\ILockingProvider;

/** Refuses every Files node the pinned native delete could remove. */
final class DeleteFormFiles {
	/**
	 * @param IRootFolder $roots Account-owned native Files roots.
	 * @param EffectiveProtection $protection Exclusion, Guests and scope checks for disclosed item names.
	 * @param IConfig $config Core transactional-locking configuration.
	 * @param ILockingProvider $locking Core storage-lock provider.
	 */
	public function __construct(private IRootFolder $roots, private EffectiveProtection $protection,
		private IConfig $config, private ILockingProvider $locking) {}

	/**
	 * @template T
	 * @param string $actor Owner of the form.
	 * @param callable():T $work Final admission and one native attempt under the storage lock.
	 * @return T The result of the validated operation.
	 */
	public function locked(string $actor, callable $work): mixed {
		$root = $this->roots->getUserFolder($actor);
		$storage = $root->getStorage();
		if (!ExclusiveLocking::available($this->config, $this->locking, $storage)) {
			throw new ToolFailure(DeleteFormMessages::filesUnknown());
		}
		// Core descendant writes take a shared ancestor lock. Lock the storage path even when Forms/ is absent.
		$path = DestinationAbsence::internal($root, Constants::FILES_FOLDER);
		try {
			$storage->acquireLock($path, ILockingProvider::LOCK_EXCLUSIVE, $this->locking);
		} catch (\Throwable) {
			throw new ToolFailure(DeleteFormMessages::filesUnknown());
		}
		try {
			return $work();
		} finally {
			$storage->releaseLock($path, ILockingProvider::LOCK_EXCLUSIVE, $this->locking);
		}
	}

	/**
	 * @param object $paths Pinned FilePathHelper.
	 * @param object $uploads Pinned UploadedFileMapper.
	 * @param string $actor Owner of the form and Files root.
	 * @param int $id Native form identity.
	 * @param bool $canReadFiles Effective Files read grant.
	 */
	public function assertNoNodes(object $paths, object $uploads, string $actor, int $id, bool $canReadFiles): void {
		try {
			$root = $this->roots->getUserFolder($actor);
			$parent = $paths->getFormsFolder($actor);
			$nodes = [];
			foreach ($parent?->getDirectoryListing() ?? [] as $node) {
				if (str_starts_with($node->getName(), $id . ' - ')) {
					$nodes[] = $node;
				}
			}
			$references = $uploads->findByFormId($id);
			if (count($references) > 200) {
				throw new ToolFailure(DeleteFormMessages::filesUnknown());
			}
			foreach ($references as $reference) {
				// The mapper's native delete uses the first node resolved from each ID, wherever it now lives.
				$matches = $root->getById($reference->getFileId());
				if (!isset($matches[0])) {
					// A registered ID could reappear outside the locked Forms path.
					throw new ToolFailure(DeleteFormMessages::filesUnknown());
				}
				$nodes[] = $matches[0];
			}
			$this->refuseNodes($nodes, $root, $actor, $canReadFiles);
		} catch (ToolFailure $failure) {
			throw $failure;
		} catch (\Throwable) {
			throw new ToolFailure(DeleteFormMessages::filesUnknown());
		}
	}

	/**
	 * @param list<Node> $nodes Nodes that native Forms would remove.
	 * @param Folder $root Actor's personal Files root.
	 * @param string $actor Authenticated owner.
	 * @param bool $canReadFiles Effective Files read grant.
	 */
	private function refuseNodes(array $nodes, Folder $root, string $actor, bool $canReadFiles): void {
		if ($nodes === []) {
			return;
		}
		$visible = [];
		$undisclosed = false;
		foreach ($nodes as $node) {
			$path = $root->getRelativePath($node->getPath());
			if (!$canReadFiles || !is_string($path) || !$node->isReadable()
				|| $this->protection->of($actor, $node) !== EffectiveProtection::REACHABLE || count($visible) >= 20) {
				$undisclosed = true;
				continue;
			}
			$visible[$path] = PlanText::inline($path, 400);
		}
		throw new ToolFailure(DeleteFormMessages::linkedNodes(array_values($visible), $undisclosed));
	}
}
