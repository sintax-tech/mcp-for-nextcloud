<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Exporting;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\{ActorRoot, CommonMessages, ExclusiveLocking, NewFileDestination, NodeAccessInfo, PathGuard};
use OCA\Mcp\Platform\Text\VisibleText;
use OCP\Files\Folder;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use OCP\Share\IManager;

/** Admits a free name through Files and describes the audience of the containing folder. */
final class ResultsDestination {
	/**
	 * @param NewFileDestination $files Protected Files creation port.
	 * @param ActorRoot $roots Actor-bound Files root.
	 * @param IManager $shares Native inherited share access.
	 * @param IConfig $config Native transactional locking configuration.
	 * @param ILockingProvider $locking Active lock provider.
	 */
	public function __construct(private NewFileDestination $files, private ActorRoot $roots, private IManager $shares,
		private IConfig $config, private ILockingProvider $locking) {}

	/**
	 * @param string $uid Authenticated actor.
	 * @param string $folderPath Actor-relative destination folder.
	 * @param string $name Exact file name, determined by this export.
	 * @return array Destination metadata and observed audience.
	 */
	public function inspect(string $uid, string $folderPath, string $name): array {
		$path = PathGuard::normalize($folderPath, 'folder');
		$dest = $this->files->inspect($uid, rtrim($path, '/') . '/' . $name);
		$root = $this->roots->get($uid);
		$folder = $path === '/' ? $root : $root->get(ltrim($path, '/'));
		if (!$folder instanceof Folder || (int)$folder->getId() !== $dest['folderId']
			|| !ExclusiveLocking::available($this->config, $this->locking, $folder->getStorage())) {
			throw new ToolFailure(CommonMessages::forbidden());
		}
		$audience = $this->shares->getAccessList($folder, true, false);
		$users = $audience['users'] ?? null;
		$mail = $audience['mail'] ?? null;
		$public = $audience['public'] ?? null;
		$remote = $audience['remote'] ?? null;
		if (!is_array($users) || !is_array($mail) || !is_bool($public) || !is_bool($remote)) {
			throw new ToolFailure(CommonMessages::forbidden());
		}
		$users = array_values(array_unique(array_diff($users, [$uid])));
		sort($users, SORT_STRING);
		sort($mail, SORT_STRING);
		$shared = $dest['requiresSharedConfirmation'] || $users !== [] || $mail !== [] || $public || $remote;
		return $dest + ['audience' => ['users' => $users,
			'mail' => array_map(static fn (string $value): string => VisibleText::markControls($value), $mail),
			'public' => $public, 'remote' => $remote, 'fullyEnumerated' => $dest['access']['scope'] === NodeAccessInfo::PERSONAL],
			'needsConfirmation' => $shared, 'audienceDigest' => hash('sha256', serialize([$users, $mail, $public, $remote]))];
	}

	/**
	 * @param string $uid Authenticated actor.
	 * @param array $dest Verified destination.
	 * @param string $bytes Native export bytes.
	 * @param bool $shared Explicitly confirmed shared impact.
	 * @return array Files readback receipt.
	 */
	public function create(string $uid, array $dest, string $bytes, bool $shared): array {
		return $this->files->create($uid, $dest['path'], $bytes, $shared, $dest['folderId']);
	}
}
