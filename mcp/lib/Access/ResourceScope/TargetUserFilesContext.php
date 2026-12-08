<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use OCP\IUserSession;

/** Reads an authorized scope target's Files metadata under that account's native mount ACL context. */
final class TargetUserFilesContext {
	/**
	 * @param IRootFolder $roots Native user trees, resolved only after the target context is active.
	 * @param IUserSession $session Request-local active account; persistent authentication is never changed.
	 * @param IUserManager $users Live target identity, independent of the request's supplied UID.
	 */
	public function __construct(private IRootFolder $roots, private IUserSession $session, private IUserManager $users) {}

	/**
	 * Only scope metadata readers may run here, never tool effects or authentication changes. The caller has already
	 * authorized the target (admin/group scope or personal read). Native mount setup and listing keep their existing
	 * platform behavior; this changes neither the persisted session nor any permission bit. Authorized CLI/internal
	 * callers may start without an active account; that null context is restored just like a previous user.
	 *
	 * @param string $uid Authorized target account.
	 * @param callable(Folder):array $read Eager metadata read; no node or lazy iterator escapes the context.
	 * @return array Materialized scope metadata.
	 * @throws PolicyUnavailable When the live target identity is unavailable or does not match the requested account.
	 */
	public function read(string $uid, callable $read): array {
		$previous = $this->session->getUser();
		$target = $this->users->get($uid);
		if ($target === null || !$target->isEnabled() || $target->getUID() !== $uid) {
			throw new PolicyUnavailable('Native resources unavailable');
		}
		try {
			// Team folders otherwise treats a foreign user's mount as a share and demands READ + SHARE.
			$this->session->setVolatileActiveUser($target);
			return $read($this->roots->getUserFolder($uid));
		} finally {
			$this->session->setVolatileActiveUser($previous);
		}
	}
}
