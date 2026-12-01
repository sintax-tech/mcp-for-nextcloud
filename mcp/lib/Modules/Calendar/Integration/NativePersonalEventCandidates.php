<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use DateTimeInterface;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{PersonalEventQuery, PersonalEventSelection, PersonalEventSource};
use OCA\Mcp\Access\Excluding\Personal\PersonalEventCandidates;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Locating\CalendarAccess;
use OCP\Calendar\ICalendar;
use OCP\Calendar\IManager;
use OCP\Constants;
use OCP\IUserSession;
use Throwable;

/** Native session-owned series picker: bounded search in one collection, followed by exact fresh GETs, without MCP filtering. */
final class NativePersonalEventCandidates implements PersonalEventCandidates {
	private const CURSOR_PREFIX = 'event-calendars:';

	/** @param IManager $manager Official native collection/search API.
	 * @param CalendarAccess $metadata Native VEVENT metadata, before every MCP policy layer.
	 * @param PersonalEventSource $source Exact original GET with native ACL/CLASS and UID revalidation.
	 * @param NativePersonalEventDescriptions $descriptions Existing exact-pointer title reader, never a UID search.
	 * @param IUserSession $session Independently checked even for empty metadata/description requests.
	 */
	public function __construct(private IManager $manager, private CalendarAccess $metadata, private PersonalEventSource $source,
		private NativePersonalEventDescriptions $descriptions, private IUserSession $session) {}

	/** {@inheritDoc} */
	public function calendars(string $actorId, ?string $cursor): array {
		try {
			$this->actor($actorId);
			$offset = $this->offset($cursor);
			$calendars = $this->collections($actorId);
			ksort($calendars, SORT_STRING);
			$items = [];
			foreach (array_slice($calendars, $offset, 50) as $calendar) {
				$items[] = ['calendarUri' => $calendar->getUri(), 'name' => $calendar->getDisplayName() ?? ''];
			}
			$next = $offset + count($items);
			return ['items' => $items, 'nextCursor' => $next < count($calendars) && $next <= 499950 ? base64_encode(self::CURSOR_PREFIX . $next) : null];
		} catch (InvalidArgumentException) { throw new InvalidArgumentException('Event selection unavailable'); }
		catch (Throwable) { throw new PolicyUnavailable('Native event selection unavailable'); }
	}

	/** {@inheritDoc} */
	public function page(string $actorId, string $calendarUri, PersonalEventQuery $query): array {
		try {
			$this->actor($actorId);
			// Validates the exact path before either native enumeration or search.
			try { \OCA\Mcp\Modules\Calendar\Writing\DavPathBuilder::calendarPath($actorId, $calendarUri); }
			catch (Throwable) { throw new InvalidArgumentException(); }
			$calendar = $this->collections($actorId, $calendarUri)[$calendarUri] ?? throw new InvalidArgumentException();
			$hits = $calendar->search($query->search, ['SUMMARY'],
				['timerange' => ['start' => $query->from, 'end' => $query->to], 'types' => ['VEVENT']], $query->pageSize, $query->offset());
			if (!array_is_list($hits) || count($hits) > $query->pageSize) { throw new PolicyUnavailable(); }
			$items = [];
			foreach ($hits as $hit) {
				try { $item = $this->item($actorId, $calendarUri, $query, $hit); }
				catch (FloatingTimezoneUnavailable) { continue; }
				if (isset($items[$item['uid']])) { throw new PolicyUnavailable(); }
				$items[$item['uid']] = $item;
			}
			return ['items' => array_values($items), 'hasMore' => count($hits) === $query->pageSize];
		} catch (InvalidArgumentException) { throw new InvalidArgumentException('Event selection unavailable'); }
		catch (Throwable) { throw new PolicyUnavailable('Native event selection unavailable'); }
	}

	/** {@inheritDoc} */
	public function describe(string $actorId, array $marks): array { return $this->descriptions->describe($actorId, $marks); }

	/** @param string $actor Exact session UID. @return void No caller-selected principal is accepted. @throws InvalidArgumentException On absent/disabled/foreign session. */
	private function actor(string $actor): void {
		$user = $this->session->getUser();
		if ($user === null || !$user->isEnabled() || $user->getUID() !== $actor) { throw new InvalidArgumentException(); }
	}

	/** @param string|null $cursor Opaque metadata offset, never a content-query capability.
	 * @return int Metadata page offset. @throws InvalidArgumentException For noncanonical or out-of-range cursors.
	 */
	private function offset(?string $cursor): int {
		if ($cursor === null) { return 0; }
		$decoded = base64_decode($cursor, true);
		if ($decoded === false || base64_encode($decoded) !== $cursor || !str_starts_with($decoded, self::CURSOR_PREFIX)) { throw new InvalidArgumentException(); }
		$raw = substr($decoded, strlen(self::CURSOR_PREFIX));
		if (preg_match('/^[1-9][0-9]{0,5}$/D', $raw) !== 1 || (int)$raw > 499950 || (int)$raw % 50 !== 0) { throw new InvalidArgumentException(); }
		return (int)$raw;
	}

	/** @param string $actor Native session principal. @param string|null $only Exact collection, if chosen.
	 * @return array<string,ICalendar> Native-readable VEVENT collections, not scoped/excluded by MCP.
	 * @throws PolicyUnavailable Indeterminate/ambiguous native metadata never yields a permissive list.
	 */
	private function collections(string $actor, ?string $only = null): array {
		$visible = [];
		foreach ($this->metadata->visible($actor, 'VEVENT') as $calendar) { $visible[$calendar->uri] = true; }
		$result = [];
		foreach ($this->manager->getCalendarsForPrincipal('principals/users/' . $actor, $only === null ? [] : [$only]) as $calendar) {
			if (!$calendar instanceof ICalendar) { throw new PolicyUnavailable(); }
			$uri = $calendar->getUri();
			if (($only !== null && $uri !== $only) || !isset($visible[$uri]) || $calendar->isDeleted()
				|| ($calendar->getPermissions() & Constants::PERMISSION_READ) === 0) { continue; }
			\OCA\Mcp\Modules\Calendar\Writing\DavPathBuilder::calendarPath($actor, $uri);
			if (isset($result[$uri])) { throw new PolicyUnavailable(); }
			$result[$uri] = $calendar;
		}
		return $result;
	}

	/** @param string $actor Session actor. @param string $calendarUri Exact collection. @param PersonalEventQuery $query Native query.
	 * @param mixed $hit Native transformed/expanded search row; never treated as original ICS.
	 * @return array{uid:string,objectUri:string,title:string,start:string,recurring:bool} Fresh owner-only projection.
	 * @throws InvalidArgumentException Missing/denied/replaced hit. @throws PolicyUnavailable Indeterminate native shape.
	 */
	private function item(string $actor, string $calendarUri, PersonalEventQuery $query, mixed $hit): array {
		if (!is_array($hit) || ($hit['type'] ?? null) !== 'VEVENT' || !is_string($hit['uid'] ?? null) || !is_string($hit['uri'] ?? null)
			|| !is_array($hit['objects'] ?? null) || !array_is_list($hit['objects'])) { throw new PolicyUnavailable(); }
		$start = $hit['objects'][0]['DTSTART'][0] ?? null;
		if (!$start instanceof DateTimeInterface) { throw new PolicyUnavailable(); }
		$selection = new PersonalEventSelection($calendarUri, $hit['uri'], $hit['uid'], $query);
		$snapshot = $this->source->read($actor, $selection);
		$events = $snapshot->calendar->select('VEVENT');
		if ($events === []) { throw new InvalidArgumentException(); }
		$chosen = null; $recurring = false;
		foreach ($events as $event) {
			if (!isset($event->UID) || (string)$event->UID !== $selection->uid) { throw new InvalidArgumentException(); }
			if ($chosen === null || !isset($event->{'RECURRENCE-ID'})) { $chosen = $event; }
			$recurring = $recurring || isset($event->RRULE) || isset($event->RDATE) || isset($event->{'RECURRENCE-ID'});
		}
		return ['uid' => $selection->uid, 'objectUri' => $selection->objectUri, 'title' => isset($chosen->SUMMARY) ? (string)$chosen->SUMMARY : '',
			'start' => $start->format(DateTimeInterface::ATOM), 'recurring' => $recurring];
	}
}
