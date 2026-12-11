<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Reading;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\AvailabilityIntervals;

/**
 * Participation result for one page of candidate windows.
 * @phpstan-type Informative array{range:array{int,int},title:string,title_hidden:bool,calendar:string,reason:string,owned:bool}
 */
final class PersonalAvailability {
	/** @var list<array{int,int}>|null Merged busy ranges, or null when the personal read failed. */
	private readonly ?array $busy;
	/** @var list<array{int,int}> Merged coverage of the readable informational occurrences. */
	private readonly array $informativeRanges;
	/** @var list<array{int,int}> Merged coverage of all personally classified occurrences. */
	private readonly array $classifiedRanges;
	/** @var list<array{int,int}> Merged internal blockers from occurrences withheld by policy or visibility. */
	private readonly array $withheld;

	/**
	 * @param list<array{int,int}>|null $busy Busy occurrences, or null if the read failed.
	 * @param list<Informative> $informative Readable informational occurrences and their internal owner preference.
	 * @param list<array{int,int}> $withheld Internal blockers that can never be presented or used to explain native busy time.
	 * @param bool $ownCalendarsComplete Whether the read covers every owned calendar.
	 */
	public function __construct(?array $busy, private readonly array $informative = [], array $withheld = [], private readonly bool $ownCalendarsComplete = true) {
		$this->busy = $busy === null ? null : AvailabilityIntervals::merge($busy);
		$this->informativeRanges = AvailabilityIntervals::merge(array_column($informative, 'range'));
		$this->classifiedRanges = AvailabilityIntervals::merge([...($this->busy ?? []), ...$this->informativeRanges]);
		$this->withheld = AvailabilityIntervals::merge($withheld);
	}

	/**
	 * @param array{int,int} $window Checked range.
	 * @param list<array{int,int}>|null $native Native busy ranges clipped to this window, or null when indeterminate.
	 * @return array{available:bool|null,conflicts:list<array{int,int}>} Verdict and native busy time explained by informational events.
	 */
	public function compare(array $window, ?array $native): array {
		if ($this->busy === null) return ['available' => null, 'conflicts' => []];
		$available = $native === null ? null : true;
		foreach ($this->busy as $range) {
			if (AvailabilityIntervals::overlap($range, $window) !== null) {
				$available = false;
				break;
			}
		}
		$conflicts = [];
		foreach ($native ?? [] as $range) {
			// Splitting a native busy period at withheld boundaries would reveal their times.
			if (!$this->ownCalendarsComplete || $this->overlapsWithheld($range)) {
				$available = false;
				continue;
			}
			if (AvailabilityIntervals::subtract($range, $this->classifiedRanges) !== []) $available = false;
			foreach ($this->informativeRanges as $informative) {
				if ($informative[0] >= $range[1]) break;
				$overlap = AvailabilityIntervals::overlap($range, $informative);
				if ($overlap !== null) array_push($conflicts, ...AvailabilityIntervals::subtract($overlap, $this->busy));
			}
		}
		return ['available' => $available, 'conflicts' => $conflicts];
	}

	/** @param array{int,int} $range Native busy period. @return bool Whether withheld time prevents explaining the period. */
	private function overlapsWithheld(array $range): bool {
		foreach ($this->withheld as $withheld) {
			if ($withheld[0] >= $range[1]) break;
			if (AvailabilityIntervals::overlap($range, $withheld) !== null) return true;
		}
		return false;
	}

	/**
	 * @param list<array{int,int}> $checked Only windows evaluated on this page.
	 * @param list<array{int,int}> $conflicts Confirmed differences within those windows.
	 * @return array<string, mixed> Sanitized personal projection shared by text and the card.
	 */
	public function details(array $checked, array $conflicts): array {
		if ($this->busy === null) return [];
		$checked = AvailabilityIntervals::merge($checked);
		$busy = [];
		$informative = [];
		foreach ($checked as $window) {
			foreach ($this->busy as $range) {
				$overlap = AvailabilityIntervals::overlap($range, $window);
				if ($overlap !== null) $busy[] = AvailabilityIntervals::iso($overlap);
			}
			foreach ($this->informative as $item) {
				$overlap = AvailabilityIntervals::overlap($item['range'], $window);
				if ($overlap === null) continue;
				$informative[] = AvailabilityIntervals::iso($overlap) + [
					'title' => $item['title_hidden'] ? Translator::t('Event without details') : $item['title'],
					'title_hidden' => $item['title_hidden'],
					'calendar' => $item['calendar'],
					'reason' => $item['reason'],
					'note' => $item['reason'] === 'declined' ? Translator::t('You declined.') : Translator::t('You are not a participant.'),
				];
			}
		}
		usort($informative, static fn (array $left, array $right): int => $left['start'] <=> $right['start']);
		$details = [
			'busy' => $busy,
			'informative' => $informative,
			'native_busy_conflicts' => array_map(AvailabilityIntervals::iso(...), AvailabilityIntervals::merge($conflicts)),
		];
		if ($conflicts !== []) {
			$details['nextcloud_warning'] = Translator::t('Nextcloud shows the indicated time as busy to people who invite you. Tell the user before scheduling a meeting at that time.');
		}
		return $details;
	}
}
