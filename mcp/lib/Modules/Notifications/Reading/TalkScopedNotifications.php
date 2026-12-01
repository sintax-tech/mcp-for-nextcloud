<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Notifications\Reading;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\TalkObjectScope;
use OCP\Notification\INotification;
use Psr\Container\ContainerInterface;

/** One lazy Talk decision before the shared inbox projection, cut or dismissal. */
final class TalkScopedNotifications {
	/** Static admission only; truncation belongs to the common native page reader. */
	private function __construct() {}
	/** @param ContainerInterface $container Lazy origin port. @param string $actor Inbox owner. @param INotification $row Owned native notification. @return bool Whether it may be projected or dismissed. @throws PolicyUnavailable On an unreadable policy or missing port. */
	public static function visible(ContainerInterface $container, string $actor, INotification $row): bool {
		if ($row->getApp() !== 'spreed') return true;
		try {
			$port = $container->get(TalkObjectScope::class);
			if (!$port instanceof TalkObjectScope) throw new PolicyUnavailable('Talk notification scope is unavailable.');
			return $port->allows($actor, $row->getObjectType(), $row->getObjectId());
		} catch (PolicyUnavailable $error) { throw $error; }
		catch (\Throwable $error) { throw new PolicyUnavailable('Talk notification scope is unavailable.', false, $error); }
	}
}
