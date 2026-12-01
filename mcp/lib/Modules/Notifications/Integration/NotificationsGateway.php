<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Integration;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Notifications\NotesNotificationScope;
use OCA\Mcp\Modules\Notifications\Reading\TablesNotificationScope;
use OCA\Mcp\Modules\Notifications\Reading\TalkScopedNotifications;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use Psr\Container\ContainerInterface;

/** Native Handler::get only; opaque projection never calls a formatter or origin service. */
final class NotificationsGateway {
	/** Common native prefix. Handler::get has no descending cursor/offset on NC34/35 (:239–260). */
	private const NATIVE_LIMIT = 200;
	/** Expanded prefix, read at most once: 1000 unique rows and at most 1200 physical rows over both calls. */
	private const NATIVE_CEILING = 1000;
	/** @param ContainerInterface $container lazy native handler @param IManager $notifications in-memory filter factory @param NotificationsSurface $surface read signature guard */
	public function __construct(private ContainerInterface $container, private IManager $notifications, private NotificationsSurface $surface) {}
	/**
	 * @param string $actor authenticated owner, never a caller-supplied target
	 * @param int $limit strict 1..200 bound
	 * @return array{items:list<array{id:int,app:string,datetime:string}>,truncated:bool} metadata whitelist
	 * @throws PolicyUnavailable on incompatible native output; never widen to an unfiltered read
	 */
	public function latest(string $actor, int $limit): array {
		if ($actor === '' || $limit < 1 || $limit > self::NATIVE_LIMIT || !$this->surface->supported()) throw new PolicyUnavailable('The notification inbox is unavailable.');
		$filter = $this->notifications->createNotification();
		$filter->setUser($actor);
		// The native factory initializes the timestamp to epoch; setDateTime deliberately rejects epoch.
		// Verify the empty filter rather than narrowing the query to the current time.
		if ($filter->getUser() !== $actor || $filter->getDateTime()->getTimestamp() !== 0 || $filter->getApp() !== ''
			|| $filter->getObjectType() !== '' || $filter->getObjectId() !== '' || $filter->getSubject() !== '' || $filter->getMessage() !== '') throw new PolicyUnavailable('The notification inbox is unavailable.');
		$handler = $this->container->get(NotificationsSurface::HANDLER);
		$items = [];
		$prefix = [];
		$visible = DeckNotificationScope::batch($this->container, $actor);
		$truncated = false;
		foreach ([self::NATIVE_LIMIT, self::NATIVE_CEILING] as $cap) {
			$rows = $handler->get($filter, $cap);
			if (!is_array($rows) || count($rows) > $cap) throw new PolicyUnavailable('The notification inbox is unavailable.');
			// A concurrent reorder cannot silently duplicate/skip a row or authorize a changed prefix.
			if ($prefix !== [] && array_slice(array_keys($rows), 0, count($prefix)) !== $prefix) throw new PolicyUnavailable('The notification inbox is unavailable.');
			$previous = PHP_INT_MAX;
			foreach ($rows as $id => $notification) {
				if (!is_int($id) || $id < 1 || $id >= $previous || !$notification instanceof INotification || $notification->getUser() !== $actor) throw new PolicyUnavailable('The notification inbox is unavailable.');
				$previous = $id;
				if (in_array($id, $prefix, true)) continue;
				if (!$visible($notification)) continue;
				if (!MailNotificationScope::visible($this->container, $actor, $notification)) continue;
				if (!TablesNotificationScope::visible($this->container, $actor, $notification)) continue;
				if (!NotesNotificationScope::visible($this->container, $actor, $notification)) continue;
				if (!TalkScopedNotifications::visible($this->container, $actor, $notification)) continue;
				$items[] = ['id' => $id, 'app' => $notification->getApp(),
					'datetime' => DateTimeImmutable::createFromInterface($notification->getDateTime())->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)];
				if (count($items) > $limit) { break; }
			}
			$truncated = count($items) > $limit || ($cap === self::NATIVE_CEILING && count($rows) === $cap);
			if (count($items) > $limit || count($rows) < $cap) { break; }
			$prefix = array_keys($rows);
		}

		return ['items' => array_slice($items, 0, $limit), 'truncated' => $truncated];
	}
}
