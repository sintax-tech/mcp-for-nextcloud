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
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use OCP\IAppConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\MaxInstancesExceededException;

/** Uses the running server's pure indexer, preserving its exact version, exclusions, RDATE and 2038 behavior. */
final class DavRecurrenceCapacity implements RecurrenceCapacity {
	/** @param ContainerInterface $container Lazy native readers; constructing a tool never loads or writes DAV. @param EmbeddedCalDavServerFactory|null $servers Optional server factory for isolated native-context tests. */
	public function __construct(private ContainerInterface $container, private ?EmbeddedCalDavServerFactory $servers = null) {}

	/** {@inheritDoc} */
	public function assertWritable(string $actor, string $calendarData, ?string $before = null, array $principals = [], bool $notify = false): void {
		try {
			$logger = $this->container->get(LoggerInterface::class);
			if (!$logger instanceof LoggerInterface) { throw new \RuntimeException('Native logger unavailable'); }
			$backend = $this->container->get(CalDavBackend::class);
			if (!$backend instanceof CalDavBackend) { throw new \RuntimeException('Native index reader unavailable'); }
			// Pure parse/index projection. Never call backend create/update or SQL.
			$backend->getDenormalizedData($calendarData);
			if (!$notify || !InvitationSettings::enabled($this->container->get(IAppConfig::class))) { return; }
			$after = Reader::read($calendarData);
			$invited = false;
			foreach ($after->select('VEVENT') as $event) { $invited = $invited || isset($event->ATTENDEE); }
			if (!$invited) { return; }
			$addresses = (new SchedulingAddresses($this->container, $this->servers))->resolve($actor, $principals);
			(new ImipRecurrenceCapacity($this->container))->assertReadable($after, $before === null ? null : Reader::read($before), $addresses);
		} catch (MaxInstancesExceededException) {
			throw CalendarException::blocked(RecurrenceMessages::nativeCapacityLimit());
		} catch (\Throwable $exception) {
			if (isset($logger) && $logger instanceof LoggerInterface) {
				$logger->error('MCP calendar: recurrence admission unavailable: {exception_class} (code {exception_code})',
					['app' => 'mcp', 'exception_class' => $exception::class, 'exception_code' => ExceptionDetails::code($exception)]);
			}
			throw CalendarException::blocked(RecurrenceMessages::nativeCapacityUnavailable());
		}
	}
}
