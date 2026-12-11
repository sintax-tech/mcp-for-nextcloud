<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Reading;

use DateTimeImmutable;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Integration\CalendarAvailability;
use OCA\Mcp\Modules\Calendar\Presentation\AvailabilityMessages;
use OCP\IUser;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Shares exact audience, native scheduling and actor-only participation across both availability tools.
 * @phpstan-type Audience array{organizer:IUser,people:array<string,string|null>,actorIds:list<string>}
 */
final class AvailabilityQuery {
	/**
	 * @param GrantPolicy $policy current operation's scope snapshot
	 * @param AvailabilityParticipants $participants exact local resolution
	 * @param CalendarAvailability $native lazy public API
	 * @param ContainerInterface $container resolves the personal event reader only for an admitted actor check
	 */
	public function __construct(
		private GrantPolicy $policy,
		private AvailabilityParticipants $participants,
		private CalendarAvailability $native,
		private ContainerInterface $container,
	) {}

	/**
	 * @param string $userId authenticated actor, never a caller-supplied organizer
	 * @return void
	 * @throws CalendarException when the public API cannot honor collection scope
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable when scope cannot be read
	 */
	public function assertUnrestricted(string $userId): void {
		if ($this->policy->scopeItems($userId, 'calendar') !== null) throw new CalendarException(AvailabilityMessages::restricted());
	}

	/**
	 * @param string $userId authenticated actor
	 * @param mixed $ids supplied exact identifiers
	 * @return Audience Resolved once per bounded call, with original input IDs preserved.
	 */
	public function audience(string $userId, mixed $ids): array {
		$resolved = $this->participants->resolve($ids);
		$actor = $this->participants->organizer($userId);
		$people = $actorIds = [];
		foreach ($resolved as $id => $participant) {
			$people[$id] = $participant['email'] ?? null;
			if (($participant['uid'] ?? null) === $actor->getUID()) $actorIds[] = (string)$id;
		}
		return ['organizer' => $actor, 'people' => $people, 'actorIds' => $actorIds];
	}

	/** @param Audience $audience Verified audience. @return bool An input ID resolved to the authenticated actor's UID. */
	public function includesActor(array $audience): bool {
		return $audience['actorIds'] !== [];
	}

	/**
	 * @param Audience $audience Verified audience.
	 * @param DateTimeImmutable $start Start of the first candidate.
	 * @param DateTimeImmutable $end End of the last candidate in this page's budget.
	 * @return PersonalAvailability|null Personal data when admitted, otherwise use only native free/busy.
	 */
	public function personal(array $audience, DateTimeImmutable $start, DateTimeImmutable $end): ?PersonalAvailability {
		if (!$this->includesActor($audience)) return null;
		try {
			$actor = $audience['organizer'];
			if (!$this->policy->granted($actor->getUID(), 'calendar', 'read')) return null;
			return $this->container->get(PersonalAvailabilityEvents::class)->read($actor, $start, $end);
		} catch (Throwable) {
			return new PersonalAvailability(null);
		}
	}

	/**
	 * @param Audience $audience Checked local participants.
	 * @param DateTimeImmutable $start inclusive start
	 * @param DateTimeImmutable $end exclusive end
	 * @param PersonalAvailability|null $personal Participation data if this page includes the authenticated actor.
	 * @return array{participants:list<array{participant:string,status:string}>,conflicts:list<array{int,int}>} Per-person verdicts and actor-only conflicts.
	 */
	public function check(array $audience, DateTimeImmutable $start, DateTimeImmutable $end, ?PersonalAvailability $personal): array {
		$actor = $audience['organizer'];
		$actorEmail = $personal === null ? null : $audience['people'][$audience['actorIds'][0]];
		try {
			$native = $this->native->window($start, $end, $actor, array_values(array_unique(array_filter($audience['people']))), $actorEmail);
		} catch (Throwable) {
			$native = ['verdicts' => [], 'actorBusy' => null];
		}
		$actorBusy = $personal?->isBusy([$start->getTimestamp(), $end->getTimestamp()]);
		$rows = [];
		foreach ($audience['people'] as $id => $email) {
			$value = $email === null ? null : ($native['verdicts'][$email] ?? null);
			if ($personal !== null && in_array((string)$id, $audience['actorIds'], true)) {
				$value = match (true) {
					$actorBusy === true => false,
					$actorBusy === false && $native['actorBusy'] !== null => true,
					default => null,
				};
			}
			$rows[] = ['participant' => (string)$id, 'status' => $value === null ? 'unknown' : ($value ? 'free' : 'busy')];
		}
		return ['participants' => $rows, 'conflicts' => $personal?->conflicts($native['actorBusy'] ?? []) ?? []];
	}
}
