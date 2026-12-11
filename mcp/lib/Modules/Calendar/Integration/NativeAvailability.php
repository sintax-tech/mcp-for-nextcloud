<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\AvailabilityAttendees;
use OCA\Mcp\Modules\Calendar\AvailabilitySource;
use OCA\Mcp\Platform\Dav\PinnedDispatch;
use OCP\Calendar\IAvailabilityResult;
use OCP\IUser;
use RuntimeException;
use Sabre\HTTP\Request;
use Sabre\VObject\Component\VCalendar;

/** One native scheduling POST per window; Sabre owns event collection, availability and ACL evaluation. */
final class NativeAvailability implements AvailabilitySource {
	/**
	 * @param AvailabilityDavServer $servers lazy native server assembly
	 * @param PinnedDispatch $dispatch validates and pins the authenticated request actor
	 * @param FreeBusyResponse $responses native response projection
	 */
	public function __construct(private AvailabilityDavServer $servers, private PinnedDispatch $dispatch, private FreeBusyResponse $responses) {}

	/**
	 * @param DateTimeInterface $start inclusive instant
	 * @param DateTimeInterface $end exclusive instant
	 * @param IUser $organizer authenticated actor, never replaced by the attendee
	 * @param list<string> $attendees requested local addresses
	 * @return list<IAvailabilityResult> successful responses; failures propagate to the caller's unknown handling
	 */
	public function checkAvailability(DateTimeInterface $start, DateTimeInterface $end, IUser $organizer, array $attendees): array {
		if ($attendees === []) return [];
		$utc = new DateTimeZone('UTC');
		$start = DateTimeImmutable::createFromInterface($start)->setTimezone($utc);
		$end = DateTimeImmutable::createFromInterface($end)->setTimezone($utc);
		$calendar = new VCalendar();
		$calendar->METHOD = 'REQUEST';
		$freeBusy = $calendar->add('VFREEBUSY', [
			'DTSTART' => $start, 'DTEND' => $end, 'ORGANIZER' => 'mailto:' . $organizer->getEMailAddress(),
		]);
		foreach (AvailabilityAttendees::normalize($attendees) as $email) $freeBusy->add('ATTENDEE', 'mailto:' . $email);
		$server = $this->servers->create($organizer);
		$path = $server->getBaseUri() . 'calendars/' . rawurlencode($organizer->getUID()) . '/outbox/';
		try {
			$request = new Request('POST', $path, ['Content-Type' => 'text/calendar', 'Depth' => '0'], $calendar->serialize());
			$request->setBaseUrl($server->getBaseUri());
			$response = $this->dispatch->send($server, $organizer->getUID(), $request);
			if ($response->getStatus() !== 200) throw new RuntimeException('Scheduling query failed');
			return $this->responses->read($response->getBodyAsString(), $start, $end, $organizer->getEMailAddress());
		} finally {
			$calendar->destroy();
		}
	}
}
