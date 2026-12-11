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
 * @phpstan-type Informative array{range:array{int,int},title:string,calendar:string,reason:string}
 */
final class PersonalAvailability {
	/** @var list<array{int,int}>|null Merged busy ranges, or null when the personal read failed. */
	private readonly ?array $busy;

	/** @param list<array{int,int}>|null $busy Busy occurrences. @param list<Informative> $informative Already safe to present. */
	public function __construct(?array $busy, private readonly array $informative = []) {
		$this->busy = $busy === null ? null : AvailabilityIntervals::merge($busy);
	}

	/** @param array{int,int} $window Checked range. @return bool|null Whether a personal commitment occupies any of it. */
	public function isBusy(array $window): ?bool {
		if ($this->busy === null) return null;
		foreach ($this->busy as $range) {
			if (AvailabilityIntervals::overlap($range, $window) !== null) return true;
		}
		return false;
	}

	/** @param list<array{int,int}> $native Native busy ranges for the actor. @return list<array{int,int}> Known native-busy/personal-free ranges. */
	public function conflicts(array $native): array {
		if ($this->busy === null) return [];
		$conflicts = [];
		foreach ($native as $range) {
			array_push($conflicts, ...AvailabilityIntervals::subtract($range, $this->busy));
		}
		return $conflicts;
	}

	/**
	 * @param list<array{int,int}> $checked Only windows evaluated on this page.
	 * @param list<array{int,int}> $conflicts Confirmed differences within those windows.
	 * @return array<string, mixed> Sanitized personal projection shared by text and the card.
	 */
	public function details(array $checked, array $conflicts): array {
		$checked = AvailabilityIntervals::merge($checked);
		$busy = [];
		$informative = [];
		foreach ($checked as $window) {
			foreach ($this->busy ?? [] as $range) {
				$overlap = AvailabilityIntervals::overlap($range, $window);
				if ($overlap !== null) $busy[] = AvailabilityIntervals::iso($overlap);
			}
			foreach ($this->informative as $item) {
				$overlap = AvailabilityIntervals::overlap($item['range'], $window);
				if ($overlap === null) continue;
				$titleHidden = $item['title'] === '';
				$informative[] = AvailabilityIntervals::iso($overlap) + [
					'title' => $titleHidden ? Translator::t('Event without details') : $item['title'],
					'title_hidden' => $titleHidden,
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
