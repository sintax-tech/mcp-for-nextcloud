<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use DateTimeInterface;
use OCA\Mcp\Modules\Calendar\AvailabilityResult;
use OCP\Calendar\IAvailabilityResult;
use RuntimeException;
use Sabre\VObject\Component\VFreeBusy;
use Sabre\VObject\Reader;
use Sabre\Xml\Service;

/** Projects native scheduling XML through Sabre's own VFREEBUSY interval evaluator. */
final class FreeBusyResponse {
	/**
	 * @param string $body native schedule-response XML
	 * @param DateTimeInterface $start inclusive instant
	 * @param DateTimeInterface $end exclusive instant
	 * @return list<IAvailabilityResult> only successful, structurally valid recipient results
	 * @throws RuntimeException when a successful response is malformed
	 */
	public function read(string $body, DateTimeInterface $start, DateTimeInterface $end): array {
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
				$results[] = new AvailabilityResult($email, $calendar->VFREEBUSY->isFree($start, $end));
			} finally {
				$calendar->destroy();
			}
		}
		return $results;
	}
}
