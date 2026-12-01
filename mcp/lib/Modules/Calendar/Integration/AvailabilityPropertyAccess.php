<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use Sabre\DAV\PropFind;
use Sabre\DAV\Server;

/** Prevents native ACL-hidden availability from being mistaken for an unset work-hours property. */
final class AvailabilityPropertyAccess {
	/** Property read by Sabre's scheduling generator. */
	public const PROPERTY = '{urn:ietf:params:xml:ns:caldav}calendar-availability';

	/**
	 * @param Server $server fresh scheduling server with its native ACL plugin
	 * @return void
	 */
	public function install(Server $server): void {
		// Native DAVACL propFind runs at priority 20 and can hide a denied property as missing.
		$server->on('propFind', static function (PropFind $find) use ($server): void {
			if (in_array(self::PROPERTY, $find->getRequestedProperties(), true)) {
				$server->getPlugin('acl')->checkPrivileges($find->getPath(), '{DAV:}read');
			}
		}, 19);
	}
}
