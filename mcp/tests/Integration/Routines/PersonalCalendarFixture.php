<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Routines;

use OCA\DAV\CalDAV\CalDavBackend;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUserManager;
use OCP\Server;
use OCP\User\Events\UserFirstTimeLoggedInEvent;
use PHPUnit\Framework\Assert;

/** Prepares a fixture user's native personal calendar within the current integration shard. */
final class PersonalCalendarFixture {
	/**
	 * Provisions an absent calendar through the same DAV event as a first login.
	 * @param string $uid Account created by the harness.
	 * @return array<string,mixed> The user's personal calendar as read from the backend.
	 */
	public static function ensureFor(string $uid): array {
		$principal = 'principals/users/' . $uid;
		$backend = Server::get(CalDavBackend::class);
		$calendar = $backend->getCalendarByUri($principal, 'personal');
		if ($calendar === null) {
			$user = Server::get(IUserManager::class)->get($uid);
			Assert::assertNotNull($user, 'The fixture user exists');
			Server::get(IEventDispatcher::class)->dispatchTyped(new UserFirstTimeLoggedInEvent($user));
			$calendar = $backend->getCalendarByUri($principal, 'personal');
		}
		Assert::assertIsArray($calendar, 'DAV provisioned the personal calendar for the fixture user');
		return $calendar;
	}
}
