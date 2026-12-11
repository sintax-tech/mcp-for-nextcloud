<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use OCA\Mcp\Modules\Calendar\AvailabilityAttendees;
use OCA\Mcp\Modules\Calendar\AvailabilityIntervals;
use OCP\Calendar\IAvailabilityResult;
use RuntimeException;
use Sabre\VObject\Component\VFreeBusy;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\Reader;
use Sabre\Xml\Service;

/** Projects native scheduling XML through Sabre's own VFREEBUSY interval evaluator. */
final class FreeBusyResponse {
	/**
	 * @param string $body native schedule-response XML
	 * @param DateTimeInterface $start inclusive instant
	 * @param DateTimeInterface $end exclusive instant
	 * @param string|null $actorEmail Authenticated recipient whose native intervals may be retained.
	 * @return list<IAvailabilityResult> only successful, structurally valid recipient results
	 * @throws RuntimeException when a successful response is malformed
	 */
	public function read(string $body, DateTimeInterface $start, DateTimeInterface $end, ?string $actorEmail = null): array {
		$xml = new Service();
		$ns = '{urn:ietf:params:xml:ns:caldav}';
		$xml->elementMap = [$ns . 'response' => 'Sabre\Xml\Deserializer\keyValue', $ns . 'recipient' => 'Sabre\Xml\Deserializer\keyValue'];
		$root = null;
		$rows = $xml->parse($body, null, $root);
		if ($root !== $ns . 'schedule-response' || !is_array($rows)) throw new RuntimeException('Invalid scheduling response');
		$results = [];
		foreach ($rows as $row) {
			if (($row['name'] ?? null) !== $ns . 'response' || !is_array($row['value'] ?? null)) {
				throw new RuntimeException('Invalid scheduling response');
			}
			$value = $row['value'];
			if (($value[$ns . 'request-status'] ?? null) !== '2.0;Success') continue;
			$email = $value[$ns . 'recipient']['{DAV:}href'] ?? null;
			$data = $value[$ns . 'calendar-data'] ?? null;
			if (!is_string($email) || !str_starts_with(strtolower($email), 'mailto:') || !is_string($data)) {
				throw new RuntimeException('Invalid scheduling result');
			}
			$calendar = Reader::read($data);
			try {
				if (!$calendar->VFREEBUSY instanceof VFreeBusy) throw new RuntimeException('Missing free/busy result');
				$available = $calendar->VFREEBUSY->isFree($start, $end);
				$periods = $actorEmail !== null && AvailabilityAttendees::address($email) === AvailabilityAttendees::address($actorEmail)
					&& count($calendar->select('VFREEBUSY')) === 1
					? $this->busyPeriods($calendar->VFREEBUSY, [$start->getTimestamp(), $end->getTimestamp()], $available) : null;
				$results[] = new AvailabilityResult($email, $available, $periods);
			} finally {
				$calendar->destroy();
			}
		}
		return $results;
	}

	/**
	 * @param VFreeBusy $freeBusy Already validated native scheduling component.
	 * @param array{int,int} $window Requested range.
	 * @param bool $available Sabre's verdict verifies the detailed projection.
	 * @return list<array{int,int}>|null Merged busy periods, or null on malformed or inconsistent evidence.
	 */
	private function busyPeriods(VFreeBusy $freeBusy, array $window, bool $available): ?array {
		try {
			if (count($freeBusy->select('DTSTART')) !== 1 || count($freeBusy->select('DTEND')) !== 1
				|| $freeBusy->DTSTART->getDateTime()->getTimestamp() > $window[0]
				|| $freeBusy->DTEND->getDateTime()->getTimestamp() < $window[1]) {
				return null;
			}
			$periods = [];
			foreach ($freeBusy->select('FREEBUSY') as $property) {
				if (isset($property['FBTYPE']) && !str_starts_with(strtoupper((string)$property['FBTYPE']), 'BUSY')) continue;
				foreach ($property->getParts() as $part) {
					$parts = explode('/', $part);
					if (count($parts) !== 2) return null;
					$start = DateTimeParser::parse($parts[0]);
					$end = DateTimeParser::parse($parts[1]);
					if (!$start instanceof DateTimeInterface) return null;
					if ($end instanceof DateInterval) $end = DateTimeImmutable::createFromInterface($start)->add($end);
					if (!$end instanceof DateTimeInterface || $end <= $start) return null;
					$overlap = AvailabilityIntervals::overlap($window, [$start->getTimestamp(), $end->getTimestamp()]);
					if ($overlap !== null) $periods[] = $overlap;
				}
			}
			return $available === ($periods === []) ? AvailabilityIntervals::merge($periods) : null;
		} catch (\Throwable) {
			return null;
		}
	}
}
