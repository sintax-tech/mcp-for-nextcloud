<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

/** A module whose published fields depend on the installed app: a client that kept an older schema gets the reason, not a schema error. */
interface ExplainsUnsupportedArguments {
	/**
	 * @param string $name tool name the user may call
	 * @param array<string, mixed> $arguments raw arguments, not validated yet
	 * @return string|null translated reason when an argument is only refused by the installed app, null otherwise
	 */
	public function unsupportedArgument(string $name, #[\SensitiveParameter] array $arguments): ?string;
}
