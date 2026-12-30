<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Sending;

/** Reads the sendable content of an already authorized draft through the native Mail integration. */
interface MailDraftSnapshot {
	/**
	 * @param string $userId Authenticated actor.
	 * @param array{account:object, mailbox:object, message:object} $found Owned, scoped cached draft.
	 * @param string $sender Address of the sending account.
	 * @return array{generation:string, digest:string, fields:array<string,mixed>, plainAlternative:?string, attachments:list<array{name:string,mime:string,bytes:string}>, inReplyTo?:string|null}
	 * @throws \OCA\Mcp\Mcp\Tools\Results\ToolFailure When a native draft cannot be reproduced safely.
	 */
	public function read(string $userId, array $found, string $sender): array;
}
