<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Settings;

/** Captured native graph and MCP results authority for a settings request. */
final readonly class SettingsContext {
	public function __construct(
		public string $version,
		public object $controller,
		public object $config,
		public object $service,
		public object $recipients,
		public object $submissions,
		public ?object $paths,
		public bool $canCount,
	) {}
}
