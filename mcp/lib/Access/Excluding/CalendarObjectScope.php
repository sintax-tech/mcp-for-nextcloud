<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use OCA\Mcp\Access\Excluding\Events\EventNotificationContext;

/** Calendar notification admission before inbox metadata or dismiss; no formatter or historical content is trusted. */
interface CalendarObjectScope {
	/** @param string $actor Fixed inbox owner. @return EventNotificationContext Fresh complete item snapshot and native owner facts.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable On policy or native metadata uncertainty.
	 */
	public function context(string $actor): EventNotificationContext;

	/** @param string $actor Inbox owner. @param string $objectType Native notification object type.
	 * @param string $objectId Native object identity, not parsed title/message data.
	 * @param CollectionExclusionSnapshot|null $snapshot Validated exclusion snapshot of this operation; null rereads for a standalone call.
	 * @param EventNotificationContext|null $items Actor-bound item facts of this operation; null prepares a fresh standalone context.
	 * @return bool Whether the notification's origin is admitted by current collection/item policy.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable On policy or native metadata failure.
	 */
	public function allows(string $actor, string $objectType, string $objectId, ?CollectionExclusionSnapshot $snapshot = null, ?EventNotificationContext $items = null): bool;
}
