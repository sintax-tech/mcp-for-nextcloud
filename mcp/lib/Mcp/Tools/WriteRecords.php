<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

use OCA\Mcp\Mcp\Activity\WriteActivity;
use OCA\Mcp\Mcp\Audit\WriteAudit;

/** The records kept of a write that ran. Each has its own switch, and one failing does not stop the other. */
final class WriteRecords {
	/**
	 * @param WriteActivity $activity feed of the account that made the write
	 * @param WriteAudit $audit audit log of the administrator
	 */
	public function __construct(private WriteActivity $activity, private WriteAudit $audit) {
	}

	/**
	 * @param array{name: string, module: string, activityTarget?:array|false} $definition tool that ran
	 * @param string $userId account that made the write
	 * @param array<string, mixed>|\Throwable $answer result of the write, or what ended it
	 */
	public function record(array $definition, string $userId, #[\SensitiveParameter] array|\Throwable $answer): void {
		$this->activity->record($definition, $userId, $answer);
		$this->audit->record($definition, $userId, $answer);
	}
}
