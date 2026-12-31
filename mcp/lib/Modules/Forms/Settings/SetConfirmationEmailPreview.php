<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Settings;

/** Delegates the SetConfirmationEmail inert plan to the settings flow. */
final class SetConfirmationEmailPreview {
	public function __construct(private SettingsFlow $flow) {}

	/** @return array<string,mixed> Complete plan for the actor. */
	public function preview(array $arguments, string $actor): array {
		return $this->flow->preview(SettingsInput::EMAIL, $arguments, $actor);
	}
}
