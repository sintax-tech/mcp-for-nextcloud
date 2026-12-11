<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Mcp\Apps\{ChatAppResources, ToolUi};
use OCA\Mcp\Modules\Calendar\Integration\SchedulingAddresses;
use OCA\Mcp\Modules\Calendar\Locating\Classification;
use OCA\Mcp\Modules\Calendar\Reading\EventParticipation;
use OCA\Mcp\Platform\Dav\Calendar;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCP\IUserManager;
use Sabre\VObject\Component\VEvent;
use Throwable;

/** Presentation of the admitted occurrences from calendar_list_events. */
final class AgendaView {
	private const KEY = 'agenda';

	/** @param UserTimezone $zones Configured display zone of the actor.
	 * @param IUserManager $users Resolves only the authenticated actor.
	 * @param SchedulingAddresses $addresses Native participation identity. */
	public function __construct(
		private UserTimezone $zones,
		private IUserManager $users,
		private SchedulingAddresses $addresses,
	) {}

	/** @return ToolUi Associations for event listing and in-app navigation. */
	public static function ui(): ToolUi {
		return new ToolUi(ChatAppResources::AGENDA_URI, ['model', 'app'], resultKey: self::KEY);
	}

	/** @param string $actor Authenticated actor. @return EventParticipation|null Omit attendance when unknown. */
	public function participation(string $actor): ?EventParticipation {
		try {
			$user = $this->users->get($actor);
			return $user === null ? null : EventParticipation::forActor($user, $this->addresses);
		} catch (Throwable) {
			return null;
		}
	}

	/** @param array<string,mixed> $item Same occurrence returned in the text result.
	 * @param VEvent $event Component already admitted to the text result.
	 * @param Calendar $calendar Admitted calendar containing the occurrence.
	 * @param string $visibility The applied CalDAV classification.
	 * @param EventParticipation|null $participation Resolved identity, if available.
	 * @param string $actor Authenticated actor.
	 * @return array<string,mixed> Public view row with minimal selection data. */
	public function event(array $item, VEvent $event, Calendar $calendar, string $visibility, ?EventParticipation $participation, string $actor): array {
		$row = array_intersect_key($item, array_fill_keys(['summary', 'start', 'end', 'allDay', 'calendar', 'availability'], true));
		$row['calendarName'] = $calendar->name;
		$row['color'] = $calendar->color;
		$row['redacted'] = $visibility !== Classification::FULL;
		if ($row['redacted']) {
			return $row;
		}
		$owned = !$calendar->subscription && $calendar->ownerPrincipal === 'principals/users/' . $actor;
		$state = $participation?->classify($event, $owned);
		$row['informative'] = $state !== null && $state !== 'busy';
		$row['participates'] = $participation?->attendance($event) === 'participates';
		return $row + array_intersect_key($item, array_fill_keys(['uid', 'recurrenceId'], true));
	}

	/** @param array<string,mixed> $result Original MCP result including its truncation block, when applicable.
	 * @param string $actor Authenticated actor.
	 * @param DateTimeImmutable $from Exact inclusive read start.
	 * @param DateTimeImmutable $to Exact exclusive read end.
	 * @param string|null $calendar Exact admitted calendar filter, when specified.
	 * @param list<array<string,mixed>> $rows Projected occurrences in text-result order.
	 * @param int|null $limit Listing ceiling, when reached.
	 * @return array<string,mixed> Original result with its Agenda view data. */
	public function result(array $result, string $actor, DateTimeImmutable $from, DateTimeImmutable $to, ?string $calendar, array $rows, ?int $limit): array {
		try {
			$zone = $this->zones->forUser($actor);
		} catch (Throwable) {
			$zone = new DateTimeZone('UTC');
		}
		$start = $from->setTimezone($zone);
		$end = $to->setTimezone($zone);
		$day = $start->setTime(0, 0);
		$view = [
			'from' => $start->format('Y-m-d\TH:i:s.vP'),
			'to' => $end->format('Y-m-d\TH:i:s.vP'),
			'timeZone' => $zone->getName(),
			'mode' => $start->format('Y-m-d') === $end->modify('-1 microsecond')->format('Y-m-d') ? 'day' : 'week',
			'navigation' => ['day' => self::navigation($day, 1), 'week' => self::navigation($day, 7)],
			'events' => $rows,
			'truncated' => $limit !== null,
		] + ($calendar === null ? [] : ['calendar' => $calendar]) + ($limit === null ? [] : ['limit' => $limit]);
		return $result + ['structuredContent' => [self::KEY => $view]];
	}

	/** @param DateTimeImmutable $day Local day anchoring the current read.
	 * @param int $days Length of this mode.
	 * @return array<string,array{from:string,to:string}> Navigation in local civil days across offset changes. */
	private static function navigation(DateTimeImmutable $day, int $days): array {
		$bounds = [];
		foreach (['previous' => -$days, 'current' => 0, 'next' => $days] as $name => $delta) {
			$start = $day->modify(sprintf('%+d days', $delta))->setTime(0, 0);
			$end = $start->modify("+$days days")->setTime(0, 0);
			$bounds[$name] = ['from' => $start->format(DATE_ATOM), 'to' => $end->format(DATE_ATOM)];
		}
		return $bounds;
	}
}
