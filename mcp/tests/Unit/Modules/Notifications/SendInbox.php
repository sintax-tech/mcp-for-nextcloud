<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCP\Notification\INotification;

/** In-memory rows of the Notifications app. */
final class SendInbox {
	/** @var array<int,INotification> stored rows by native id */
	public array $rows = [];
	/** Dispatches the tool made. */
	public int $dispatches = 0;

	/** @param INotification $notification stored as the next id */
	public function store(INotification $notification): void {
		$this->rows[count($this->rows) + 1] = $notification;
	}
}
