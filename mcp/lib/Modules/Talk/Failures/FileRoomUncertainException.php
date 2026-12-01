<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Failures;

use RuntimeException;
use Throwable;

/**
 * Talk's createConversation() failed after it had started: in Talk 24.0.6 and 25.0.6 Manager::createRoom() inserts the
 * room before it dispatches RoomCreatedEvent, so a failing listener leaves a room that was never handed back. The room
 * may exist; the cause is kept only for the server log.
 */
final class FileRoomUncertainException extends RuntimeException {
	/**
	 * @param Throwable $previous the failure of the native call
	 */
	public function __construct(Throwable $previous) {
		parent::__construct('createConversation failed after it started', 0, $previous);
	}
}
