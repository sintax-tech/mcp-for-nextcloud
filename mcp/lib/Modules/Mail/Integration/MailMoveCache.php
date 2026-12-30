<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\Locating\MailCacheGeneration;
use Psr\Container\ContainerInterface;

/** Reconciles the Mail 6 cache after the server has acknowledged a move. */
final class MailMoveCache {
	/** @param MailServices $services Native Mail services. @param ContainerInterface $container Resolves native synchronization. */
	public function __construct(private readonly MailServices $services, private readonly ContainerInterface $container) {}

	/**
	 * @param string $userId Actor.
	 * @param object $account Native account.
	 * @param object $source Native source mailbox.
	 * @param object $message Native cached message.
	 * @param object $destination Native destination mailbox.
	 * @param int|null $newUid UID returned by the server, when known.
	 * @return bool Whether this move needs no further destination synchronization.
	 */
	public function reconcile(string $userId, object $account, object $source, object $message, object $destination, ?int $newUid): bool {
		if (!$this->services->versionProfile()->needsProfile()) {
			return true;
		}
		if ($newUid !== null) {
			$updated = clone $message;
			$updated->setUid($newUid);
			$updated->setMailboxId((int)$destination->getId());
			$this->services->messageMapper($userId)->update($updated);
			return true;
		}
		$sync = $this->container->get(\OCA\Mail\Service\Sync\SyncService::class);
		$sync->syncMailbox($account, $source, \Horde_Imap_Client::SYNC_VANISHEDUIDS, false, null);
		if (MailCacheGeneration::of($destination) === null) {
			return false;
		}
		$sync->syncMailbox($account, $destination, \Horde_Imap_Client::SYNC_NEWMSGSUIDS, false, null);
		return true;
	}
}
