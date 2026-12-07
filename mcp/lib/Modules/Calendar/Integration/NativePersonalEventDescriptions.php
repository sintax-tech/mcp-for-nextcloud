<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{PersonalEventPointer, PersonalEventSource};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCP\IUserSession;
use Throwable;

/** Owner-only labels from at most fifty exact GETs; no UID scan, time-window invention or selection cache. */
final class NativePersonalEventDescriptions {
	/** @param PersonalEventSource $source Existing exact native ACL/CLASS reader. @param IUserSession $session Enabled current actor. */
	public function __construct(private PersonalEventSource $source, private IUserSession $session) {}

	/** @param string $actorId Enabled session actor, independently checked even for empty/missing pointers.
	 * @param array<string,array{uid:string,pointer:?PersonalEventPointer}> $marks At most fifty own opaque marks and expected UIDs.
	 * @return array<string,array{available:bool,title?:string,calendarName?:string}> Exactly the input keys; no title/name for unavailable locators.
	 * @throws InvalidArgumentException Invalid/foreign request, before any content access.
	 * @throws PolicyUnavailable Indeterminate native reads, never a partial response or private exception chain.
	 */
	public function describe(string $actorId, array $marks): array {
		try {
			$user = $this->session->getUser();
			if ($user === null || !$user->isEnabled() || $user->getUID() !== $actorId || count($marks) > 50) { throw new InvalidArgumentException(); }
			foreach ($marks as $id => $mark) {
				if (!is_string($id) || $id === '' || !is_array($mark)) { throw new InvalidArgumentException(); }
				$keys = array_keys($mark);
				sort($keys);
				if ($keys !== ['pointer', 'uid'] || !is_string($mark['uid'])
					|| ($mark['pointer'] !== null && !$mark['pointer'] instanceof PersonalEventPointer)) { throw new InvalidArgumentException(); }
				EventExclusionIdentity::personal($actorId, $mark['uid']);
			}
		} catch (Throwable) { throw new InvalidArgumentException('Event descriptions unavailable'); }
		$result = [];
		foreach ($marks as $id => $mark) {
			$result[$id] = ['available' => false];
			if ($mark['pointer'] === null) { continue; }
			try {
				$snapshot = $this->source->readPointer($actorId, $mark['pointer'], $mark['uid']);
				$events = $snapshot->calendar->select('VEVENT');
				if ($events === []) { throw new PolicyUnavailable(); }
				$chosen = null;
				foreach ($events as $event) {
					if (!isset($event->UID) || (string)$event->UID !== $mark['uid']) { throw new InvalidArgumentException(); }
					if ($chosen === null || !isset($event->{'RECURRENCE-ID'})) { $chosen = $event; }
				}
				$result[$id] = ['available' => true, 'title' => isset($chosen->SUMMARY) ? (string)$chosen->SUMMARY : ''];
			} catch (InvalidArgumentException|FloatingTimezoneUnavailable) { /* Stale, missing, denied or replaced locator: the identity still protects. */ }
			catch (Throwable) { throw new PolicyUnavailable('Native event descriptions unavailable'); }
		}
		return $result;
	}
}
