<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Editing;

/** Shows every message of the list before the user confirms it, with its state on the mail server, where nothing changes. */
final class SetFlagsBatchPreview {
	/** @param FlagMessageContext $context per-call collaborators, including the actor timezone */
	public function __construct(private FlagMessageContext $context) {
	}

	/** @param array<string, mixed> $arguments validated arguments @param string $userId authenticated user UID @return array<string, mixed> signed plan */
	public function plan(array $arguments, string $userId): array {
		return $this->context->plansOf($userId)->plan($userId, MailFlagBatchRequest::of($arguments));
	}
}
