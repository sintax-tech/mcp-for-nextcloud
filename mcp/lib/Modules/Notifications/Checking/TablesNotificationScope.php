<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Checking;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\TablesObjectScope;
use OCP\Notification\INotification;
use Psr\Container\ContainerInterface;

/** Filters owned Tables notification metadata through an Access port; it never loads a native formatter. */
final class TablesNotificationScope {
	/** @param ContainerInterface $container Lazy optional-app port. @param string $actor Notification owner. @param INotification $notification Native owned notification. @return bool Whether projection/dismissal may see it. */
	public static function visible(ContainerInterface $container, string $actor, INotification $notification): bool {
		if ($notification->getApp() !== 'tables') return true;
		try {
			$port = $container->get(TablesObjectScope::class);
			if (!$port instanceof TablesObjectScope) throw new PolicyUnavailable('Tables notification scope is unavailable.');
			return $port->allows($actor, $notification->getObjectType(), $notification->getObjectId());
		} catch (PolicyUnavailable $e) { throw $e; }
		catch (\Throwable $e) { throw new PolicyUnavailable('Tables notification scope is unavailable.', false, $e); }
	}
	/** Static projection guard only. */
	private function __construct() {}
}
