<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use Closure;
use DateTimeZone;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Presentation\{CalendarMessages, RecurrenceMessages};
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Recur\RRuleIterator;
use Sabre\VObject\Settings;

/**
 * The nominal instances of one master, before EXDATE and before any override moves them: DTSTART, the RRULE slots and
 * the RDATE values. The RRULE slots come from Sabre's own rule iterator, asked separately from RDATE, because the
 * native EventIterator prefers RDATE over RRULE when both exist; no instance is ever generated here.
 */
final class NominalSet {
	/** @param ExplicitDates $dates RDATE and EXDATE values. */
	public function __construct(private ExplicitDates $dates = new ExplicitDates()) {}

	/**
	 * @param VEvent $master Series master.
	 * @param string $key {@see InstanceKey} of an original identity.
	 * @return bool Whether the identity is DTSTART, an RRULE slot or an RDATE value, whether excluded or not.
	 * @throws CalendarException When the repetition cannot be read or the walk passes the native ceiling.
	 */
	public function contains(VEvent $master, string $key): bool {
		return $key === InstanceKey::of($master->DTSTART) || in_array($key, $this->dates->keys($master, 'RDATE'), true) || $this->isRuleSlot($master, $key);
	}

	/**
	 * @param VEvent $master Series master.
	 * @param string $key Identity to look for.
	 * @return bool Whether the RRULE produces exactly this identity; false without RRULE.
	 * @throws CalendarException When the repetition cannot be read or the walk passes the native ceiling.
	 */
	public function isRuleSlot(VEvent $master, string $key): bool {
		$found = false;
		$this->walk($master, $key, static function (string $slot) use ($key, &$found): void { $found = $found || $slot === $key; });
		return $found;
	}

	/**
	 * @param VEvent $master Series master.
	 * @param string $key Identity of the cut.
	 * @return int RRULE slots strictly before it, DTSTART included, as COUNT counts them.
	 * @throws CalendarException When the repetition cannot be read or the walk passes the native ceiling.
	 */
	public function ruleSlotsBefore(VEvent $master, string $key): int {
		$slots = 0;
		$this->walk($master, $key, static function (string $slot) use ($key, &$slots): void { if (InstanceKey::before($slot, $key)) { ++$slots; } });
		return $slots;
	}

	/**
	 * @param VEvent $master Series master.
	 * @param string $limit Last identity of interest, inclusive.
	 * @return list<string> Every RRULE slot up to the limit, DTSTART included; none without RRULE.
	 * @throws CalendarException When the repetition cannot be read or the walk passes the native ceiling.
	 */
	public function ruleSlotsUntil(VEvent $master, string $limit): array {
		$slots = [];
		$this->walk($master, $limit, static function (string $slot) use (&$slots): void { $slots[] = $slot; });
		return $slots;
	}

	/**
	 * @param VEvent $master Series master.
	 * @return list<string> Keys of its EXDATE values.
	 * @throws CalendarException When a value cannot be read.
	 */
	public function excluded(VEvent $master): array {
		return $this->dates->keys($master, 'EXDATE');
	}

	/**
	 * @param VEvent $master Series master.
	 * @param string $key Identity of the cut.
	 * @param Closure(string): bool $live Whether a nominal identity is a live occurrence: not excluded, or overridden and not cancelled.
	 * @return bool Whether at least one nominal instance strictly before it is live, so the old series keeps an occurrence.
	 * @throws CalendarException When the repetition cannot be read or the walk passes the native ceiling.
	 */
	public function realBefore(VEvent $master, string $key, Closure $live): bool {
		$candidates = [InstanceKey::of($master->DTSTART), ...$this->dates->keys($master, 'RDATE')];
		$this->walk($master, $key, static function (string $slot) use (&$candidates): void { $candidates[] = $slot; });
		foreach ($candidates as $candidate) {
			if (InstanceKey::before($candidate, $key) && $live($candidate)) { return true; }
		}
		return false;
	}

	/**
	 * @param VEvent $master Series master.
	 * @param string $limit Last identity of interest, inclusive.
	 * @param Closure(string): void $visit Receives the key of each RRULE slot up to the limit, in order.
	 * @return void Nothing without RRULE.
	 * @throws CalendarException When there are several RRULE, the rule cannot be read, or the walk passes the native ceiling.
	 */
	private function walk(VEvent $master, string $limit, Closure $visit): void {
		$rules = $master->select('RRULE');
		if ($rules === []) { return; }
		if (count($rules) > 1) { throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition()); }
		$hasTime = $master->DTSTART->hasTime();
		try {
			$slots = new RRuleIterator(reset($rules)->getParts(), $master->DTSTART->getDateTime(new DateTimeZone('UTC')));
		} catch (\Throwable) {
			throw CalendarException::conflict(RecurrenceMessages::unreadableRepetition());
		}
		$steps = 0;
		while ($slots->valid()) {
			if (Settings::$maxRecurrences !== -1 && ++$steps > Settings::$maxRecurrences) {
				throw CalendarException::limit(CalendarMessages::expansionLimit());
			}
			$slot = InstanceKey::instant($slots->current(), $hasTime);
			if (InstanceKey::before($limit, $slot)) { return; }
			$visit($slot);
			$slots->next();
		}
	}
}
