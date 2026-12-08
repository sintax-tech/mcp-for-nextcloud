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
use OCA\Mcp\Modules\Calendar\Writing\IndexedRange;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/** The range of the running server's own pure indexer, the one that fills firstoccurence and lastoccurence; never SQL or a write. */
final class DavIndexedRange implements IndexedRange {
	/** @param ContainerInterface $container Lazy native readers; constructing a tool never loads DAV. */
	public function __construct(private ContainerInterface $container) {}

	/** {@inheritDoc} */
	public function range(string $calendarData): array {
		try {
			$backend = $this->container->get(CalDavBackend::class);
			if (!$backend instanceof CalDavBackend) { throw new \RuntimeException('Native index reader unavailable'); }
			$data = $backend->getDenormalizedData($calendarData);
			return ['first' => (int)($data['firstOccurence'] ?? 0), 'last' => (int)($data['lastOccurence'] ?? 0)];
		} catch (\Throwable $exception) {
			try {
				$logger = $this->container->get(LoggerInterface::class);
				if ($logger instanceof LoggerInterface) {
					$logger->error('MCP calendar: native index range unavailable: {exception_class} (code {exception_code})',
						['app' => 'mcp', 'exception_class' => $exception::class, 'exception_code' => ExceptionDetails::code($exception)]);
				}
			} catch (\Throwable) {
				// The refusal below does not depend on the log.
			}
			throw CalendarException::blocked(RecurrenceMessages::nativeCapacityUnavailable());
		}
	}
}
