<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Scheduling;

use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;

use OCP\IAppConfig;
use OCA\Mcp\Modules\Calendar\Presentation\GuestDisclosure;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;

/**
 * Builds the `scheduling` block a write answers with.
 *
 * The block never claims that a message was delivered. It reports what was requested, whether the
 * server has e-mail invitations switched on, and the SCHEDULE-STATUS the Nextcloud scheduler left
 * on each guest. Sabre writes that status as a parameter of the ATTENDEE it hands back
 * (sabre/dav/lib/CalDAV/Schedule/Plugin.php:631-643), so it is read from the object re-read after
 * the write, never from what we sent.
 *
 * `dav/sendInvitations` decides whether the IMipPlugin is even loaded
 * (apps/dav/lib/CalDAV/EmbeddedCalDavServer.php:97-99); it is the same condition reported as
 * `imipEnabled`. With it off an internal guest can still be delivered to the local CalDAV inbox.
 */
final class Scheduling {
	/**
	 * @param IAppConfig $config Nextcloud configuration
	 * @param GuestDisclosure|null $guests Optional participant classification from admitted native objects.
	 */
	public function __construct(private IAppConfig $config, private ?GuestDisclosure $guests = null) {}

	/**
	 * @return bool whether the server would try to send invitations by e-mail
	 */
	public function imipEnabled(): bool {
		return InvitationSettings::enabled($this->config);
	}

	/**
	 * @param bool $requested whether the caller asked for invitations to be scheduled
	 * @param VCalendar|null $vcalendar object re-read after the write, or null when there is none
	 * @param string $note sentence appended to the result, from CalendarMessages
	 * @param VEvent|null $selected Readback of a selected occurrence; null retains the master-based whole-event report.
	 * @param string|null $actor Actor requesting opt-in participant classification, or null for the released report.
	 * @return array<string, mixed> the scheduling block of the tool result
	 */
	public function report(bool $requested, ?VCalendar $vcalendar, string $note = '', ?VEvent $selected = null, ?string $actor = null): array {
		$block = ['requested' => $requested, 'imipEnabled' => $this->imipEnabled(), 'message' => $this->message($requested, $note)];
		$participants = $this->participants($vcalendar, $requested, $selected);
		if ($participants !== []) {
			$block['participants'] = $participants;
		}
		if ($actor !== null) {
			$event = $selected ?? ($vcalendar === null ? null : (new StoredEvent(0, '', '', $vcalendar))->master());
			$disclosure = $this->guests?->describe($event, $actor, $requested) ?? [];
			if ($disclosure !== []) {
				$block['guestDisclosure'] = $disclosure;

			}
		}
		return $this->mask($block);
	}

	/** @param array<string,mixed> $block Native scheduling report. @return array<string,mixed> Report with private account delivery details suppressed. */
	public function mask(array $block): array {
		foreach ($block['participants'] ?? [] as $index => $participant) {
			if ($participant['scheduleStatus'] === null) { continue; }
			if (!($this->guests?->visible($participant['email']) ?? false)) {
				$block['participants'][$index]['scheduleStatus'] = null;
				$block['participants'][$index]['meaning'] = CalendarMessages::scheduleStatus('ausente');
			}
		}
		return $block;
	}

	/**
	 * @param bool $requested whether the caller asked for invitations
	 * @param string $note extra sentence from the caller
	 * @return string the honest one-line summary
	 */
	private function message(bool $requested, string $note): string {
		if (!$requested) {
			return CalendarMessages::schedulingSuppressed();
		}
		$base = CalendarMessages::schedulingHandedOver();
		if (!$this->imipEnabled()) {
			$base .= ' (' . CalendarMessages::imipDisabled() . ')';
		}
		return $note === '' ? $base : $base . $note;
	}

	/**
	 * @param VCalendar|null $vcalendar object re-read after the write
	 * @param bool $requested false suppresses historical scheduler status in this result
	 * @param VEvent|null $selected Individually read exception, or null for the published master report.
	 * @return list<array{email:string, scheduleStatus:string|null, meaning:string}> one entry per guest
	 */
	private function participants(?VCalendar $vcalendar, bool $requested, ?VEvent $selected): array {
		if ($vcalendar === null) {
			return [];
		}
		// The guests of the master, the VEVENT without RECURRENCE-ID, wherever the object stores it: a changed occurrence
		// keeps guests and statuses of its own, which are not those of the event.
		$event = $selected ?? (new StoredEvent(0, '', '', $vcalendar))->master() ?? $vcalendar->VEVENT;
		if ($event === null || !isset($event->ATTENDEE)) {
			return [];
		}
		$out = [];
		foreach ($event->select('ATTENDEE') as $attendee) {
			// A prior delivery status can survive a suppressed edit. It says nothing about
			// this request, so do not attribute it to a call that explicitly scheduled nothing.
			$status = $requested ? ($attendee['SCHEDULE-STATUS'] ?? null) : null;
			$code = $status === null ? null : $this->baseCode((string)$status);
			$out[] = [
				'email' => (string)$attendee,
				'scheduleStatus' => $status === null ? null : (string)$status,
				'meaning' => $code === null ? CalendarMessages::scheduleStatus('ausente') : CalendarMessages::scheduleStatus($code),
			];
		}
		return $out;
	}

	/**
	 * @param string $status full SCHEDULE-STATUS, e.g. "1.2;Message delivered locally"
	 * @return string the leading code, e.g. "1.2"
	 */
	private function baseCode(string $status): string {
		$code = strtok($status, ';');
		return $code === false ? $status : $code;
	}
}
