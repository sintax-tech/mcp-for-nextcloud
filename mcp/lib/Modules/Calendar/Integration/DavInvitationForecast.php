<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use OCA\Mcp\Modules\Calendar\Scheduling\InvitationForecast;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * The forecast of the running server: the scheduling addresses the actor's embedded server reads for the principals,
 * then the pinned broker over clones. A series nobody is invited to has no message and reads no native service.
 */
final class DavInvitationForecast implements InvitationForecast {
	/** @param ContainerInterface $container Lazy native readers. @param EmbeddedCalDavServerFactory|null $servers Optional server factory for isolated native-context tests. */
	public function __construct(private ContainerInterface $container, private ?EmbeddedCalDavServerFactory $servers = null) {}

	/** {@inheritDoc} */
	public function messages(string $actor, array $principals, string $after, ?string $before): array {
		try {
			$proposed = Reader::read($after);
			$stored = $before === null ? null : Reader::read($before);
			if (!$proposed instanceof VCalendar || ($stored !== null && !$stored instanceof VCalendar)) { throw new \RuntimeException('Not a calendar object'); }
			if (!$this->invited($proposed) && ($stored === null || !$this->invited($stored))) { return []; }
			$addresses = (new SchedulingAddresses($this->container, $this->servers))->resolve($actor, $principals);
			return (new NativeInvitationForecast($this->container))->messages($proposed, $stored, $addresses);
		} catch (\Throwable $exception) {
			try {
				$logger = $this->container->get(LoggerInterface::class);
				if ($logger instanceof LoggerInterface) {
					$logger->error('MCP calendar: invitation forecast unavailable: {exception_class} (code {exception_code})',
						['app' => 'mcp', 'exception_class' => $exception::class, 'exception_code' => ExceptionDetails::code($exception)]);
				}
			} catch (\Throwable) {
				// The refusal below does not depend on the log.
			}
			throw CalendarException::blocked(RecurrenceMessages::nativeCapacityUnavailable());
		}
	}

	/** @param VCalendar $calendar Object. @return bool Whether any component invites somebody. */
	private function invited(VCalendar $calendar): bool {
		foreach ($calendar->select('VEVENT') as $event) {
			if (isset($event->ATTENDEE)) { return true; }
		}
		return false;
	}
}
