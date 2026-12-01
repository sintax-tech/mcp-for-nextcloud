<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Checking;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\NotesObjectScope;
use OCP\Notification\INotification;
use Psr\Container\ContainerInterface;
use Throwable;

/** The shared Notes-origin check for inbox projection and dismissal, before metadata or effects. */
final class NotesNotificationScope {
	/** Static decision only. */
	private function __construct() {}

	/**
	 * @param ContainerInterface $container Lazy Access port binding from the Notes module.
	 * @param string $actor Authenticated owner of the notification.
	 * @param INotification $notification Native row already checked for ownership.
	 * @return bool Whether the origin may be exposed or dismissed.
	 * @throws PolicyUnavailable When the policy or its binding cannot be resolved.
	 */
	public static function visible(ContainerInterface $container, string $actor, INotification $notification): bool {
		if ($notification->getApp() !== 'notes') { return true; }
		try {
			$port = $container->get(NotesObjectScope::class);
			if (!$port instanceof NotesObjectScope) { throw new PolicyUnavailable('The notification inbox is unavailable.'); }
			return $port->allows($actor, $notification->getObjectType(), $notification->getObjectId());
		} catch (PolicyUnavailable $error) { throw $error;
		} catch (Throwable $error) {
			throw new PolicyUnavailable('The notification inbox is unavailable.', previous: $error);
		}
	}
}
