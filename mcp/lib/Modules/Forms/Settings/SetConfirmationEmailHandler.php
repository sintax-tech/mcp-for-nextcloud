<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Settings;

/** Delegates the SetConfirmationEmail confirmed effect to the settings flow. */
final class SetConfirmationEmailHandler {
	public function __construct(private SettingsFlow $flow) {}

	/** @return array<string,mixed> Observed result for the actor. */
	public function handle(array $arguments, string $actor): array {
		return $this->flow->handle(SettingsInput::EMAIL, $arguments, $actor);
	}
}
