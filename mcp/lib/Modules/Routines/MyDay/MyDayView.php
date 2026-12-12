<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Routines\MyDay;

/** Projects the already-neutralized routines_my_day payload into the structured view object for the chat card. */
final class MyDayView {
	private function __construct() {
	}

	/**
	 * @param array<string, mixed> $payload sanitized My Day payload
	 * @return array<string, mixed> view payload carried under structuredContent['myDay']
	 */
	public static function project(array $payload): array {
		return [
			'date' => (string)$payload['date'],
			'timeZone' => (string)$payload['timeZone'],
			'calendar' => $payload['calendar'],
			'tasks' => $payload['tasks'],
			'mail' => $payload['mail'],
			'talk' => $payload['talk'],
		];
	}
}
