<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCP\Notification\INotification;

/** The read prefix of the Notifications Handler, with its exact signature. */
final class SendHandlerStub {
	/** @param SendInbox $inbox rows @param bool $fails whether reading fails */
	public function __construct(private SendInbox $inbox, private bool $fails = false) {
	}

	/**
	 * @param INotification $notification filter on app, user and object
	 * @param int $limit most rows
	 * @return array<int,INotification> matching rows, newest first
	 */
	public function get(INotification $notification, int $limit = 25): array {
		if ($this->fails) {
			throw new \RuntimeException('database gone');
		}
		$rows = array_filter($this->inbox->rows, static fn (INotification $row): bool => $row->getApp() === $notification->getApp()
			&& $row->getUser() === $notification->getUser() && $row->getObjectType() === $notification->getObjectType()
			&& $row->getObjectId() === $notification->getObjectId());
		krsort($rows);
		return array_slice($rows, 0, $limit, true);
	}
}
