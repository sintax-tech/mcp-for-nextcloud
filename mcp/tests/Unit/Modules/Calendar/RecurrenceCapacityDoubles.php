<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Integration\DavRecurrenceCapacity;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** Gives the real adapter a native-shaped, read-only source; no production fallback or backend writes. */
final class RecurrenceCapacityDoubles {
	/** Static test wiring only. */
	private function __construct() {}

	/** @param \Closure(string): array<string, mixed> $read Native indexing operation. @param LoggerInterface|null $logger Captures safe diagnostic metadata only. @return DavRecurrenceCapacity Real admission adapter. */
	public static function adapter(\Closure $read, ?LoggerInterface $logger = null): DavRecurrenceCapacity {
		if (!class_exists(\OCA\DAV\CalDAV\CalDavBackend::class, false)) {
			require_once __DIR__ . '/../../../stubs/OCA/DAV/CalDAV/CalDavBackend.php';
		}
		$backend = new class($read) extends \OCA\DAV\CalDAV\CalDavBackend {
			/** @param \Closure(string): array<string, mixed> $read Native indexing, never persistence. */
			public function __construct(private \Closure $read) {}
			/** @param string $calendarData Serialized calendar object. @return array<string, mixed> Index metadata. */
			public function getDenormalizedData(string $calendarData): array { return ($this->read)($calendarData); }
		};
		$container = new class($backend, $logger ?? new NullLogger()) implements ContainerInterface {
			/** @param object $backend Only this test's native-shaped reader. @param LoggerInterface $logger Test-owned safe diagnostics. */
			public function __construct(private object $backend, private LoggerInterface $logger) {}
			/** @param string $id Requested service. @return object Native-shaped index reader. */
			public function get(string $id): object {
				if ($id === LoggerInterface::class) { return $this->logger; }
				if ($id !== \OCA\DAV\CalDAV\CalDavBackend::class) { throw new \RuntimeException('Unexpected service'); }
				return $this->backend;
			}
			/** @param string $id Requested service. @return bool Only the native reader and logger are available. */
			public function has(string $id): bool { return in_array($id, [\OCA\DAV\CalDAV\CalDavBackend::class, LoggerInterface::class], true); }
		};
		return new DavRecurrenceCapacity($container);
	}
}
