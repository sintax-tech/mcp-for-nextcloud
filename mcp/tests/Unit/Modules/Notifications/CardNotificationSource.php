<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCP\Notification\INotification;

/** Exact pinned Handler::get prefix shape; no offset or descending cursor exists natively. */
final class CardNotificationSource {
	/** @var list<int> Requested native prefix sizes. */
	public array $calls = [];
	/** @var \Closure(array):array|null Concurrent native change before the expanded read. */
	public ?\Closure $change = null;
	/** @param array<int,INotification> $rows Native descending owned metadata. */
	public function __construct(private array $rows) {}
	/** @param INotification $filter Exact owner filter. @param int $limit Native prefix cap. @return array Owned rows. */
	public function get(INotification $filter, int $limit = 25): array {
		$this->calls[] = $limit;
		if ($limit === 1000 && $this->change !== null) { $this->rows = ($this->change)($this->rows); }
		return array_slice($this->rows, 0, $limit, true);
	}
}
