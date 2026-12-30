<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Sending;

/** Reads the native draft and previews its send without staging it. */
final class SendDraftPreview {
	/** @param SendDraftPlan $plans The draft snapshot and confirmation state. */
	public function __construct(private SendDraftPlan $plans) {}

	/**
	 * @param array<string,mixed> $arguments Validated tool arguments.
	 * @param string $userId Authenticated actor.
	 * @return array<string,mixed> Plan for the draft.
	 */
	public function plan(array $arguments, string $userId): array {
		return $this->plans->resolve($userId, SendDraftId::from($arguments))['plan'];
	}
}
