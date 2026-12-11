<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\AvailabilityAttendees;
use OCA\Mcp\Modules\Calendar\AvailabilitySource;
use OCP\IUser;
use Psr\Container\ContainerInterface;

/** Lazy native scheduling adapter; native CalDAV scheduling evaluates the organizer's free/busy privileges. */
final class CalendarAvailability {
	/** @param ContainerInterface $container resolves the availability source only when a permitted read actually runs */
	public function __construct(private ContainerInterface $container) {}

	/**
	 * @param DateTimeImmutable $start inclusive start
	 * @param DateTimeImmutable $end exclusive end
	 * @param IUser $organizer authenticated actor
	 * @param list<string> $emails verified unambiguous local account addresses
	 * @return array<string, bool|null> normalized address to verdict; missing or conflicting results remain unknown
	 */
	public function check(DateTimeImmutable $start, DateTimeImmutable $end, IUser $organizer, array $emails): array {
		return $this->window($start, $end, $organizer, $emails)['verdicts'];
	}

	/**
	 * @param DateTimeImmutable $start Inclusive start.
	 * @param DateTimeImmutable $end Exclusive end.
	 * @param IUser $organizer Authenticated actor.
	 * @param list<string> $emails Verified local account addresses.
	 * @param string|null $actorEmail The actor's checked address, if personal comparison is in use.
	 * @return array{verdicts:array<string,bool|null>,actorBusy:list<array{int,int}>|null} Aggregate native verdicts and optional actor-only evidence.
	 */
	public function window(DateTimeImmutable $start, DateTimeImmutable $end, IUser $organizer, array $emails, ?string $actorEmail = null): array {
		if ($emails === []) return ['verdicts' => [], 'actorBusy' => null];
		// Sabre writes an offset-only zone as an unresolvable TZID and reads it back as UTC wall time; UTC keeps the instant.
		$utc = new DateTimeZone('UTC');
		$results = $this->container->get(AvailabilitySource::class)->checkAvailability($start->setTimezone($utc), $end->setTimezone($utc), $organizer, $emails);
		$verdicts = [];
		$actorBusy = null;
		$seenActor = false;
		foreach ($results as $result) {
			$email = AvailabilityAttendees::address($result->getAttendeeEmail());
			if (!in_array($email, $emails, true)) continue;
			$value = $result->isAvailable();
			$verdicts[$email] = array_key_exists($email, $verdicts) && $verdicts[$email] !== $value ? null : $value;
			if ($email === $actorEmail) {
				$periods = $result instanceof AvailabilityResult ? $result->busyPeriods : null;
				$actorBusy = !$seenActor || $actorBusy === $periods ? $periods : null;
				$seenActor = true;
			}
		}
		return ['verdicts' => $verdicts, 'actorBusy' => $actorBusy];
	}
}
