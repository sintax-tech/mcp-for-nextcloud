<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

use OCA\Mcp\Platform\Logging\ExceptionDetails;
use Psr\Log\LoggerInterface;

/** Records every attempt on a restricted module with its outcome, the refused ones included. */
final class ModuleAudit {
	/** @param LoggerInterface $logger receives an audit that failed, without the arguments */
	public function __construct(private LoggerInterface $logger) {
	}

	/**
	 * @param ToolModule $module module of the tool; only a {@see RestrictedModule} is audited
	 * @param string $tool tool name
	 * @param string $userId authenticated user
	 * @param string $outcome one of the RestrictedModule outcomes
	 * @param array<string, mixed> $arguments arguments of the call
	 * @return bool false when the audit failed: the caller decides what that costs
	 */
	public function record(ToolModule $module, string $tool, string $userId, string $outcome, #[\SensitiveParameter] array $arguments): bool {
		if (!$module instanceof RestrictedModule) {
			return true;
		}
		try {
			$module->audit($tool, $userId, $outcome, $arguments);
			return true;
		} catch (\Throwable $e) {
			try {
				$this->logger->error('MCP audit failed: {tool}, {outcome}: {exception_class} (code {exception_code})', ['app' => 'mcp', 'tool' => $tool, 'outcome' => $outcome, 'exception_class' => $e::class, 'exception_code' => ExceptionDetails::code($e)]);
			} catch (\Throwable) {
				// Even the contingency logger can fail; preserve the original outcome.
			}
			return false;
		}
	}
}
