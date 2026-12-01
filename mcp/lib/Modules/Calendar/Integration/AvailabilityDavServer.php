<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use OCA\DAV\CalDAV\DefaultCalendarValidator;
use OCA\DAV\DAV\CustomPropertiesBackend;
use OCA\DAV\Db\PropertyMapper;
use OCA\DAV\ServerFactory;
use OCP\IDBConnection;
use OCP\IUser;
use Psr\Container\ContainerInterface;
use Sabre\DAV\PropertyStorage\Plugin;
use Sabre\DAV\Server;

/** Adds native property storage missing from the NC34/35 attendee-availability server. */
final class AvailabilityDavServer {
	/** @param ContainerInterface $container resolves DAV only when a permitted query actually runs */
	public function __construct(private ContainerInterface $container) {}

	/**
	 * @param IUser $organizer explicit authenticated actor; constructing the backend never reads a session
	 * @return Server fresh native scheduling server, never the server used for event writes
	 */
	public function create(IUser $organizer): Server {
		$server = $this->container->get(ServerFactory::class)->createAttendeeAvailabilityServer();
		// Same backend constructor as Server.php:315-326 (34.0.4), :317-328 (35.0.1), with an explicit actor.
		$server->addPlugin(new Plugin(new CustomPropertiesBackend(
			$server, $server->tree, $this->container->get(IDBConnection::class), $organizer,
			$this->container->get(PropertyMapper::class), $this->container->get(DefaultCalendarValidator::class),
		)));
		(new AvailabilityPropertyAccess())->install($server);
		return $server;
	}
}
