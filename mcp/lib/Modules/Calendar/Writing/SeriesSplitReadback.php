<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Writing;

use OCA\Mcp\Modules\Calendar\Presentation\GuestDisclosure;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarStore, Classification, EventRepository};
use OCA\Mcp\Platform\Dav\Calendar;
use Sabre\VObject\Component\{VCalendar, VEvent};

/** Independent whole-object evidence from the exact URI; proposed content and PUT response metadata are never readback. */
final class SeriesSplitReadback {
	/** @param CalendarStore $store Native read port. @param EventRepository $events Existing safe parser. @param Classification $classification FULL visibility of every component. @param SeriesSplitReadmission $admission Current session, grants, scoped collection and owner. @param GuestDisclosure|null $guests Optional participant classification from admitted native objects. */
	public function __construct(private CalendarStore $store, private EventRepository $events, private Classification $classification, private SeriesSplitReadmission $admission, private ?GuestDisclosure $guests = null) {}

	/** @param Calendar $source Prepared collection. @param string $uri Exact object URI written. @param string $uid Proposed UID, never a search for another resource. @param VCalendar $proposal Detached prepared document. @param bool $notify Whether this PUT requested scheduling. @param string $actor Explicit actor. @param bool $discloseGuests Include opt-in participant classification. @return array{readback:string, etag?:string, hidden?:bool} Only current observed metadata; no raw calendar data or unobserved ETag. */
	public function read(Calendar $source, string $uri, string $uid, VCalendar $proposal, bool $notify, string $actor, bool $discloseGuests = false): array {
		try { $calendar = $this->admission->visible($source, $actor); }
		catch (\Throwable) { return ['readback' => 'unavailable', 'hidden' => true]; }
		try {
			$row = $this->store->object($calendar->id, $uri);
			if ($row === null || $row['deleted'] || $row['uri'] !== $uri || trim($row['etag'], "\" \t\r\n") === '') {
				return ['readback' => 'unavailable'];
			}
			$written = $this->events->parse($row['data']);
			if ($written === null) { return ['readback' => 'unavailable']; }
			try { $this->classification->assertModifiable($written, $calendar, $actor); }
			catch (\Throwable) { return ['readback' => 'unavailable', 'hidden' => true]; }
			$events = $written->select('VEVENT');
			$masters = array_filter($events, static fn (VEvent $event): bool => !isset($event->{'RECURRENCE-ID'}));
			$identity = count($masters) === 1 && $events !== [];
			foreach ($events as $event) { $identity = $identity && (string)$event->UID === $uid; }
			$expected = clone $proposal; $observed = clone $written;
			if ($notify) { SchedulingStatusProjection::strip($expected); SchedulingStatusProjection::strip($observed); }
			$result = ['readback' => $identity && $expected->serialize() === $observed->serialize() ? 'verified' : 'different', 'etag' => $row['etag']];
			if ($discloseGuests) {
				$disclosure = $this->guests?->describe(reset($masters) ?: null, $actor, $notify) ?? [];
				if ($disclosure !== []) { $result['guestDisclosure'] = $disclosure; }
			}
			return $result;
		} catch (\Throwable) { return ['readback' => 'unavailable']; }
	}
}
