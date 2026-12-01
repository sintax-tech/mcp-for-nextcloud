<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Initializing;

/** Side-effect-free initialization prerequisites, shared by preview and confirmed effect. */
interface FileRoomChecks {
	/** @param string $userId authenticated caller @param string $path actor-relative path @return FileRoomDraft native-admitted file and room name */
	public function check(string $userId, string $path): FileRoomDraft;
}
