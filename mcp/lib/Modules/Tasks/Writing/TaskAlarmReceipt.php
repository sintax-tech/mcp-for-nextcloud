<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tasks\Writing;
use OCA\Mcp\Modules\Tasks\Composing\TaskAlarms;
use Sabre\VObject\Component\VTodo;
/** Reports native read-back evidence without claiming notification delivery. */
final class TaskAlarmReceipt {
	/** @param VTodo $requested Draft written once. @param VTodo $observed Native read-back. @return array<string,mixed> Verification result. */
	public function read(VTodo $requested, VTodo $observed): array {
		$before=TaskAlarms::inspect($requested);
		$after=TaskAlarms::inspect($observed);
		return ['status'=>$before === $after ? 'applied' : 'unverified','requested'=>$before,'observed'=>$after,'notificationDeliveryVerified'=>false];
	}
}
