<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\MyDay;

/**
 * Optional read ports for routines_my_day. An unbound port stays null and yields an unavailable block without
 * blocking container construction or reading any other module.
 */
final class MyDaySources {
	public function __construct(
		private ?MyDayCalendarRead $calendar = null,
		private ?MyDayTasksRead $tasks = null,
		private ?MyDayMailRead $mail = null,
		private ?MyDayTalkRead $talk = null,
	) {
	}

	/** @return list<string> bound source names, in card order */
	public function available(): array {
		$sources = [];
		if ($this->calendar !== null) {
			$sources[] = 'calendar';
		}
		if ($this->tasks !== null) {
			$sources[] = 'tasks';
		}
		if ($this->mail !== null) {
			$sources[] = 'mail';
		}
		if ($this->talk !== null) {
			$sources[] = 'talk';
		}
		return $sources;
	}

	public function calendar(): ?MyDayCalendarRead {
		return $this->calendar;
	}

	public function tasks(): ?MyDayTasksRead {
		return $this->tasks;
	}

	public function mail(): ?MyDayMailRead {
		return $this->mail;
	}

	public function talk(): ?MyDayTalkRead {
		return $this->talk;
	}
}
