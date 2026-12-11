<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Reading;

use LogicException;
use OCA\Mcp\Mcp\Tools\Schema\SchemaBuilder;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Failures\CalendarFailures;
use OCA\Mcp\Modules\Calendar\Locating\CalendarStore;
use OCA\Mcp\Modules\Calendar\Locating\CalendarEventPolicy;
use OCA\Mcp\Modules\Calendar\Locating\Classification;
use OCA\Mcp\Modules\Calendar\Locating\EventExpander;
use OCA\Mcp\Modules\Calendar\Locating\EventRepository;
use OCA\Mcp\Modules\Calendar\Locating\ScopedCalendarAccess;
use OCA\Mcp\Modules\Calendar\Locating\SubscriptionStore;
use OCA\Mcp\Modules\Calendar\Presentation\AgendaView;
use OCA\Mcp\Modules\Calendar\Presentation\EventAlarmListing;
use OCA\Mcp\Modules\Calendar\Presentation\EventMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * calendar_list_events: occurrences overlapping a window of at most 366 days, capped at 2 000 items.
 */
final class ListEventsHandler implements CalendarEventListing {
	/** Most items returned by one call; beyond it the list is cut and flagged. */
	public const MAX_ITEMS = 2000;

	/**
	 * @param ScopedCalendarAccess $access the calendars the tools may reach: native visibility and ACL, narrowed by the resource scope
	 * @param CalendarStore $store calendar storage port
	 * @param EventRepository $events iCalendar parsing
	 * @param Classification $classification CLASS rules
	 * @param EventExpander $expander recurrence expansion
	 * @param EventMapper $mapper output mapping
	 * @param DateInput $dates date parsing
	 * @param ITimeFactory $time clock
	 * @param LoggerInterface $logger logger (never receives event content)
	 * @param SubscriptionStore|null $subscriptions independently typed subscription cache port
	 * @param AgendaView|null $agenda optional projection of the admitted occurrences
	 */
	public function __construct(
		private ScopedCalendarAccess $access,
		private CalendarStore $store,
		private EventRepository $events,
		private Classification $classification,
		private EventExpander $expander,
		private EventMapper $mapper,
		private DateInput $dates,
		private ITimeFactory $time,
		private LoggerInterface $logger,
		private ?SubscriptionStore $subscriptions = null,
		private ?AgendaView $agenda = null,
	) {}

	/**
	 * @param array{calendar?: string, from?: string, to?: string} $arguments tool arguments, already validated against the schema
	 * @param string $userId authenticated UID
	 * @param AgendaView|null $agenda optional projection for this request
	 * @return array{content: list<array{type:string, text:string}>} items, plus {truncated, limit} when cut
	 * @throws CalendarException when the calendar is not visible or a limit is exceeded
	 * @throws CalendarArgumentException on invalid dates
	 */
	private function read(array $arguments, string $userId, ?AgendaView $agenda): array {
		[$from, $to] = $this->dates->window($arguments['from'] ?? null, $arguments['to'] ?? null, $this->time->now());
		$policy = $this->events->policySnapshot();
		$calendars = isset($arguments['calendar'])
			? [$this->access->resolve($userId, $arguments['calendar'])]
			: $this->access->visible($userId);
		$items = [];
		$rows = [];
		$participation = null;
		$identityResolved = false;
		$truncated = false;
		foreach ($calendars as $calendar) {
			$store = $calendar->subscription ? $this->subscriptions : $this->store;
			if ($store === null) {
				throw new LogicException('Subscription cache port is not bound');
			}
			foreach ($store->objects($calendar->id, $store->eventUrisInRange($calendar->id, $from, $to)) as $row) {
				$vcalendar = $this->events->parse($row['data']);
				if ($vcalendar === null) {
					$this->logger->warning('MCP calendar: invalid calendar object skipped: {exception_class}', ['app' => 'mcp', 'exception_class' => 'Sabre\VObject\ParseException']);
					continue;
				}
				$vcalendar = CalendarEventPolicy::visibleSeries($vcalendar, $policy, $userId, $calendar->ownerId);
				$timezone = CalendarEventPolicy::timezone($calendar, $vcalendar, $policy, $userId);
				$masters = [];
				foreach ($vcalendar->select('VEVENT') as $event) {
					if (!isset($event->{'RECURRENCE-ID'}) && $this->classification->visibilityOf($event, $vcalendar, $calendar, $userId) === Classification::FULL) {
						$masters[(string)$event->UID] = CalendarEventPolicy::projectSource($event, $policy, $userId, $calendar->ownerId, $timezone);
					}
				}
				foreach ($this->expander->occurrences($vcalendar, $from, $to, $timezone, CalendarEventPolicy::include($policy, $userId, $calendar->ownerId, $timezone)) as $occurrence) {
					// The CLASS belongs to the component the occurrence comes from: a private override of a public series
					// is hidden alone, and an override with no CLASS takes the one of its master.
					$visibility = $this->classification->visibilityOf($occurrence['event'], $vcalendar, $calendar, $userId);
					if ($visibility === Classification::HIDDEN) {
						continue;
					}
					if (count($items) >= self::MAX_ITEMS) {
						$truncated = true;
						break 3;
					}
					$item = $this->mapper->toItem($occurrence['event'], $occurrence['start'], $occurrence['end'], $calendar, $visibility,
						$masters[(string)$occurrence['event']->UID] ?? null)
						+ EventAlarmListing::fields($occurrence['event'], $visibility, $calendar, $userId)
						+ ($calendar->subscription ? ['subscription' => true, 'readOnly' => true, 'provenance' => 'untrusted-third-party-cache', 'lastUpdated' => $calendar->lastUpdated] : []);
					$items[] = $item;
					if ($agenda !== null) {
						if (!$identityResolved && $visibility === Classification::FULL) {
							$participation = $agenda->participation($userId);
							$identityResolved = true;
						}
						$rows[] = $agenda->event($item, $occurrence['event'], $calendar, $visibility, $participation, $userId);
					}
				}
			}
		}
		$result = $truncated ? SchemaBuilder::result($items, ['truncated' => true, 'limit' => self::MAX_ITEMS]) : SchemaBuilder::result($items);
		return $agenda === null ? $result : $agenda->result($result, $userId, $from, $to,
			isset($arguments['calendar']) ? $calendars[0]->path : null, $rows, $truncated ? self::MAX_ITEMS : null);
	}

	/**
	 * The read as the module answers it: a refusal the user can read becomes an error result.
	 *
	 * @param string $userId authenticated user
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param bool $chatApps whether the transport can display the event listing view
	 * @return array<string, mixed> the MCP result, or the error result of a refusal the user can read
	 * @throws CalendarArgumentException on an argument the schema cannot validate (-32602)
	 * @throws RuntimeException on any other failure, which the registry reports generically
	 */
	public function handle(string $userId, array $arguments, bool $chatApps = false): array {
		return CalendarFailures::run(fn (): array => $this->read($arguments, $userId, $chatApps ? $this->agenda : null));
	}
}
