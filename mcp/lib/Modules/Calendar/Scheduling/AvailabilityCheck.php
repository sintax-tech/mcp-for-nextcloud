<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Scheduling;

use DateTimeImmutable;
use OCA\Mcp\Modules\Calendar\AvailabilityAttendees;
use OCA\Mcp\Modules\Calendar\AvailabilitySource;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Asks Nextcloud whether the attendees of an event are free in a time range.
 *
 * Uses the native scheduling pipeline, which only reports on accounts of this instance and never
 * exposes the content of an appointment: only the free/busy verdict per attendee comes back.
 * Neither e-mail addresses nor appointment content are ever logged: a failure records the exception class only.
 */
final class AvailabilityCheck {
	/**
	 * @param AvailabilitySource $availability native scheduling query
	 * @param IUserManager $users resolves the organizer account
	 * @param LoggerInterface $logger receives the failure warning
	 */
	public function __construct(
		private AvailabilitySource $availability,
		private IUserManager $users,
		private LoggerInterface $logger,
	) {}

	/**
	 * @param string $organizerUid acting user, from whose perspective the check runs; never reported
	 * @param DateTimeImmutable $start start of the range
	 * @param DateTimeImmutable $end end of the range
	 * @param list<array{uid:string, email:string, displayName:string}> $attendees as returned by AttendeeResolver::resolve()
	 * @return array{busy: list<array{uid:string, displayName:string}>, unverifiable: list<array{uid:string, displayName:string}>, failed: bool} the busy and unverifiable attendees, and whether the check itself failed
	 *   failed is true when the API threw or the organizer does not exist; busy and unverifiable are then empty
	 */
	public function check(string $organizerUid, DateTimeImmutable $start, DateTimeImmutable $end, array $attendees): array {
		$external = array_values(array_map(static fn (array $guest): array => ['uid' => $guest['uid'], 'displayName' => $guest['displayName']],
			array_filter($attendees, static fn (array $guest): bool => ($guest['kind'] ?? '') === 'external')));
		$attendees = array_values(array_filter($attendees, static fn (array $guest): bool => ($guest['kind'] ?? '') !== 'external'));
		$empty = ['busy' => [], 'unverifiable' => $external, 'failed' => false];
		if ($attendees === []) {
			return $empty;
		}
		$failed = ['busy' => [], 'unverifiable' => $external, 'failed' => true];

		$organizer = $this->users->get($organizerUid);
		if ($organizer === null) {
			$this->logger->warning('Availability check skipped: organizer account not found');
			return $failed;
		}

		$emails = array_map(fn (array $a): string => AvailabilityAttendees::address($a['email']), $attendees);
		try {
			$results = $this->availability->checkAvailability($start, $end, $organizer, $emails);
		} catch (\Throwable $e) {
			// Only the class is logged: a core message can carry appointment text or addresses.
			$this->logger->warning('Availability check failed: ' . $e::class);
			return $failed;
		}

		$verdict = [];
		foreach ($results as $result) {
			$key = AvailabilityAttendees::address($result->getAttendeeEmail());
			$value = $result->isAvailable();
			$verdict[$key] = array_key_exists($key, $verdict) && $verdict[$key] !== $value ? null : $value;
		}

		$busy = [];
		$unverifiable = $external;
		foreach ($attendees as $attendee) {
			$entry = ['uid' => $attendee['uid'], 'displayName' => $attendee['displayName']];
			$key = AvailabilityAttendees::address($attendee['email']);
			if (!array_key_exists($key, $verdict) || $verdict[$key] === null) {
				$unverifiable[] = $entry;
			} elseif ($verdict[$key] === false) {
				$busy[] = $entry;
			}
		}
		return ['busy' => $busy, 'unverifiable' => $unverifiable, 'failed' => false];
	}

}
