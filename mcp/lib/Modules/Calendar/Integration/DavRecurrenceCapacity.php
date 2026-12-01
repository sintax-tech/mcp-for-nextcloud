<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use OCA\Mcp\Modules\Calendar\Scheduling\InvitationSettings;
use OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity;
use OCP\IAppConfig;
use Psr\Container\ContainerInterface;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\MaxInstancesExceededException;

/** Uses the running server's pure indexer, preserving its exact version, exclusions, RDATE and 2038 behavior. */
final class DavRecurrenceCapacity implements RecurrenceCapacity {
	/** Native property read by the scheduling plugin for each calendar principal. */
	private const ADDRESSES = '{urn:ietf:params:xml:ns:caldav}calendar-user-address-set';

	/** @param ContainerInterface $container Lazy native readers; constructing a tool never loads or writes DAV. */
	public function __construct(private ContainerInterface $container) {}

	/** {@inheritDoc} */
	public function assertWritable(string $calendarData, ?string $before = null, array $principals = [], bool $notify = false): void {
		try {
			$backend = $this->container->get(CalDavBackend::class);
			if (!$backend instanceof CalDavBackend) { throw new \RuntimeException('Native index reader unavailable'); }
			// Pure parse/index projection. Never call backend create/update or SQL.
			$backend->getDenormalizedData($calendarData);
			if (!$notify || !InvitationSettings::enabled($this->container->get(IAppConfig::class))) { return; }
			$after = Reader::read($calendarData);
			$invited = false;
			foreach ($after->select('VEVENT') as $event) { $invited = $invited || isset($event->ATTENDEE); }
			if (!$invited) { return; }
			$server = (new EmbeddedCalDavServerFactory($this->container))->create();
			$addresses = [];
			foreach (array_unique($principals) as $principal) {
				$properties = $server->getProperties($principal, [self::ADDRESSES]);
				if (!isset($properties[self::ADDRESSES])) { throw new \RuntimeException('Native scheduling addresses unavailable'); }
				array_push($addresses, ...$properties[self::ADDRESSES]->getHrefs());
			}
			if ($addresses === []) { throw new \RuntimeException('Native scheduling addresses unavailable'); }
			(new ImipRecurrenceCapacity($this->container))->assertReadable($after, $before === null ? null : Reader::read($before), array_values(array_unique($addresses)));
		} catch (MaxInstancesExceededException) {
			throw CalendarException::blocked(RecurrenceMessages::nativeCapacityLimit());
		} catch (\Throwable) {
			throw CalendarException::blocked(RecurrenceMessages::nativeCapacityUnavailable());
		}
	}
}
