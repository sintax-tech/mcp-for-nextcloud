<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Initializing;

use OCA\Mcp\Modules\Talk\Checking\ConversationScope;

/** Initialization always invents a token; no restricted scope can admit it automatically. */
final class ScopedFileRoomChecks implements FileRoomChecks {
	/** @param FileRoomChecks $native existing pure prerequisites @param ConversationScope $scope operation snapshot */
	public function __construct(private FileRoomChecks $native, private ConversationScope $scope) {}
	/** {@inheritDoc} */
	public function check(string $userId, string $path): FileRoomDraft {
		$this->scope->assertMayCreate($userId);
		return $this->native->check($userId, $path);
	}
}
