<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Reading;

use OCA\Mcp\Modules\Calendar\Integration\SchedulingAddresses;
use OCP\IUser;
use Sabre\VObject\Component\VEvent;

/** Applies the personal availability rule to the effective VEVENT of one occurrence. */
final class EventParticipation {
	/** @var array<string, true> Normalized calendar addresses of the authenticated actor. */
	private array $addresses = [];

	/** @param list<string> $addresses Native calendar-user-address-set hrefs. @param string $principal Exact actor principal. */
	public function __construct(array $addresses, string $principal) {
		foreach (['principal:' . $principal, ...$addresses] as $address) {
			$key = self::identity($address);
			if ($key !== null) $this->addresses[$key] = true;
		}
	}

	/** @param IUser $actor Authenticated actor.
	 * @param SchedulingAddresses $addresses Native resolver for this actor.
	 * @return self The same identity for event listing and personal availability. */
	public static function forActor(IUser $actor, SchedulingAddresses $addresses): self {
		$uid = $actor->getUID();
		return new self([...$addresses->forActor($uid), 'mailto:' . $actor->getEMailAddress()], 'principals/users/' . $uid);
	}

	/**
	 * @param VEvent $event Expanded component, including any recurrence override.
	 * @param bool $owned Whether the calendar belongs to the actor.
	 * @return 'busy'|'declined'|'not_participating'|'shared_calendar'|null Busy, a reason for an informational event, or an ignored event.
	 */
	public function classify(VEvent $event, bool $owned): ?string {
		if (!self::canBlockTime($event)) return null;
		$attendance = $this->attendance($event);
		return match ($attendance) {
			'participates' => 'busy',
			null => $owned ? 'busy' : 'shared_calendar',
			default => $attendance,
		};
	}

	/** @param VEvent $event Effective occurrence.
	 * @return 'participates'|'declined'|'not_participating'|null Explicit actor attendance, or no participants declared. */
	public function attendance(VEvent $event): ?string {
		$organizers = $event->select('ORGANIZER');
		$attendees = $event->select('ATTENDEE');
		if ($organizers === [] && $attendees === []) return null;
		foreach ($organizers as $organizer) {
			if ($this->matches((string)$organizer)) return 'participates';
		}
		$declined = false;
		foreach ($attendees as $attendee) {
			if (!$this->matches((string)$attendee)) continue;
			if (strtoupper((string)($attendee['PARTSTAT'] ?? '')) !== 'DECLINED') return 'participates';
			$declined = true;
		}
		return $declined ? 'declined' : 'not_participating';
	}

	/** @param VEvent $event Effective occurrence. @return bool Whether the event is active and not marked transparent. */
	public static function canBlockTime(VEvent $event): bool {
		return strtoupper((string)($event->STATUS ?? '')) !== 'CANCELLED'
			&& strtoupper((string)($event->TRANSP ?? '')) !== 'TRANSPARENT';
	}

	/** @param string $address Native occurrence address. @return bool Whether it belongs to the actor. */
	private function matches(string $address): bool {
		$key = self::identity($address);
		return $key !== null && isset($this->addresses[$key]);
	}

	/** @param string $address iCalendar address or CalDAV href. @return string|null Canonical mail or exact principal identity. */
	private static function identity(string $address): ?string {
		[$scheme, $value] = explode(':', trim($address), 2) + [1 => ''];
		$value = rawurldecode($value);
		return match (strtolower($scheme)) {
			'mailto' => $value === '' ? null : 'mailto:' . strtolower($value),
			'principal' => str_starts_with($value, 'principals/users/') ? 'principal:' . $value : null,
			default => null,
		};
	}
}
