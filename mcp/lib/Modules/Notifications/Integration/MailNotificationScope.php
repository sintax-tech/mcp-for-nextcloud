<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Notifications\Integration;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\MailObjectScope;
use OCP\Notification\INotification;
use Psr\Container\ContainerInterface;
use Throwable;

/** The same Mail decision guards list and dismiss; no subject parameters, formatter or delegation lookup is needed. */
final class MailNotificationScope {
	/** Native Mail app id, compared exactly. */
	public const APP = 'mail';
	/** One stateless decision shared by the two inbox adapters. */
	private function __construct() {}

	/**
	 * @param ContainerInterface $container lazy Mail-owned scope port
	 * @param string $actor authenticated inbox owner
	 * @param INotification $notification native notification already owned by the actor
	 * @return bool legacy visibility when unrestricted; otherwise only the pinned quota subject of an admitted own account
	 * @throws PolicyUnavailable when the port or policy cannot be read
	 */
	public static function visible(ContainerInterface $container, string $actor, INotification $notification): bool {
		if ($notification->getApp() !== self::APP) {
			return true;
		}
		try {
			$port = $container->get(MailObjectScope::class);
		} catch (Throwable $error) {
			throw new PolicyUnavailable('The notification inbox is unavailable.', previous: $error);
		}
		if (!$port instanceof MailObjectScope) {
			throw new PolicyUnavailable('The notification inbox is unavailable.');
		}
		// Unknown subjects must not claim a quota by reusing its object type. The Mail port preserves unrestricted behavior.
		$type = $notification->getSubject() === 'quota_depleted' ? $notification->getObjectType() : '';
		return $port->allows($actor, $type, $notification->getObjectId());
	}
}
