<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Integration;

use OCA\Mcp\Access\Excluding\CollectionExclusionSnapshot;
use OCA\Mcp\Access\Excluding\Events\EventNotificationContext;
use Closure;
use OCA\Mcp\Access\Excluding\Cards\{CardProtections, CardProtectionSnapshot};
use OCA\Mcp\Access\Excluding\CollectionExclusions;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\DeckObjectScope;
use OCA\Mcp\Access\Excluding\CalendarObjectScope;
use OCP\Notification\INotification;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Whether a notification may leave the inbox adapters under the caller's Deck board scope (SC-DK): a notification of
 * the Deck app about a board outside the scope is treated as absent by the listing and by dismiss, with no count. The
 * Deck port is resolved lazily and only for a Deck notification, so the other apps cost nothing; a port that cannot
 * be resolved or answered is unavailability, never an unfiltered inbox.
 */
final class DeckNotificationScope {
	/** App id of the Deck notifications. */
	public const APP = 'deck';

	/** Not instantiable: one pure decision shared by the listing and dismiss. */
	private function __construct() {}

	/** @param ContainerInterface $container Required policy and object-scope ports.
	 * @param string $actor Inbox owner, fixed for this operation.
	 * @return Closure(INotification):bool Admission for one page or dismiss operation; snapshot is lazy and never retained across calls.
	 */
	public static function batch(ContainerInterface $container, string $actor): Closure {
		$snapshot = null;
		$items = null;
		$cards = null;
		return static function (INotification $notification) use ($container, $actor, &$snapshot, &$items, &$cards): bool {
			if (in_array($notification->getApp(), ['deck', 'dav', 'calendar'], true) && $snapshot === null) {
				try {
					$policy = $container->get(CollectionExclusions::class);
					if (!$policy instanceof CollectionExclusions) { throw new PolicyUnavailable(); }
					$snapshot = CollectionExclusionSnapshot::fromStore($policy);
				} catch (Throwable $e) { throw new PolicyUnavailable('The notification inbox is unavailable.', previous: $e); }
			}
			if (in_array($notification->getApp(), ['dav', 'calendar'], true) && $items === null) {
				try {
					$calendar = $container->get(CalendarObjectScope::class);
					if (!$calendar instanceof CalendarObjectScope) { throw new PolicyUnavailable(); }
					$items = $calendar->context($actor);
				} catch (Throwable) { throw new PolicyUnavailable('The notification inbox is unavailable.'); }
			}
			if ($notification->getApp() === self::APP && $cards === null) {
				$cards = self::cards($container);
			}
			return self::visible($container, $actor, $notification, $snapshot, $items, $cards);
		};
	}

	/**
	 * @param ContainerInterface $container the adapter's container, holding the Deck module's port
	 * @param string $actor authenticated owner of the inbox
	 * @param INotification $notification native notification already owned by the actor
	 * @param CollectionExclusionSnapshot|null $snapshot Validated policy of the owning batch; null for a standalone admission.
	 * @param EventNotificationContext|null $items Actor-bound item facts, separate from the collection snapshot.
	 * @return bool False for a notification whose native origin is outside current scope or exclusions.
	 * @throws PolicyUnavailable when the scope or the port cannot be read
	 */
	public static function visible(ContainerInterface $container, string $actor, INotification $notification, ?CollectionExclusionSnapshot $snapshot = null, ?EventNotificationContext $items = null, ?CardProtectionSnapshot $cards = null): bool {
		if (in_array($notification->getApp(), ['dav', 'calendar'], true)) {
			try { $calendar = $container->get(CalendarObjectScope::class); }
			catch (Throwable) { throw new PolicyUnavailable('The notification inbox is unavailable.'); }
			if (!$calendar instanceof CalendarObjectScope) { throw new PolicyUnavailable('The notification inbox is unavailable.'); }
			try { return $calendar->allows($actor, (string)$notification->getObjectType(), (string)$notification->getObjectId(), $snapshot, $items); }
			catch (Throwable) { throw new PolicyUnavailable('The notification inbox is unavailable.'); }
		}
		if ($notification->getApp() !== self::APP) {
			return true;
		}
		try {
			$port = $container->get(DeckObjectScope::class);
		} catch (Throwable $e) {
			throw new PolicyUnavailable('The notification inbox is unavailable.', previous: $e);
		}
		if (!$port instanceof DeckObjectScope) {
			throw new PolicyUnavailable('The notification inbox is unavailable.');
		}
		return $port->allows($actor, (string)$notification->getObjectType(), (string)$notification->getObjectId(), $snapshot, $cards ?? self::cards($container));
	}
	/** @param ContainerInterface $container Mandatory item port, resolved only for Deck notifications.
	 * @return CardProtectionSnapshot One immutable snapshot shared by the page or dismiss lookup.
	 * @throws PolicyUnavailable No absent port or unreadable policy becomes an unrestricted inbox.
	 */
	private static function cards(ContainerInterface $container): CardProtectionSnapshot {
		try {
			$port = $container->get(CardProtections::class);
			if (!$port instanceof CardProtections) { throw new PolicyUnavailable(); }
			return $port->snapshot();
		} catch (Throwable) { throw new PolicyUnavailable('The notification inbox is unavailable.'); }
	}

}
