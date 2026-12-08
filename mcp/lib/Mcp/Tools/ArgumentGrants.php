<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\L10n\Translator;

/**
 * Admission of an argument that needs its own grant ({@see ToolDefinition::$argumentGrants}), decided by the mere
 * presence of the argument and before its content is validated, so a person without the grant always reads the
 * refusal of the grant, never a validation error about a field they may not use. A grant that cannot be resolved
 * now is never read as an allow: the registry answers 503.
 */
final class ArgumentGrants {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param GrantPolicy $policy the MCP policy
	 * @param array{module: string, argumentGrants?: array<string, string>} $definition the tool definition
	 * @param array<string, mixed> $arguments raw arguments of the call
	 * @param string $userId authenticated user
	 * @return string|null the refusal of the first argument whose grant is denied, or null when every one is granted
	 * @throws PolicyUnavailable when a grant is unknown or cannot be read now
	 */
	public static function refusal(GrantPolicy $policy, array $definition, array $arguments, string $userId): ?string {
		foreach ($definition['argumentGrants'] ?? [] as $argument => $operation) {
			if (array_key_exists($argument, $arguments) && !$policy->granted($userId, $definition['module'], $operation)) {
				return self::message($argument, $definition['module'] . '.' . $operation);
			}
		}
		return null;
	}

	/**
	 * @param string $argument name of the argument
	 * @param string $grant `<module>.<operation>` it needs
	 * @return string the translated refusal, the same wherever the grant is checked again
	 */
	public static function message(string $argument, string $grant): string {
		return Translator::t('The %1$s argument needs the %2$s permission of this app, which is not granted to you.', [$argument, $grant]);
	}
}
