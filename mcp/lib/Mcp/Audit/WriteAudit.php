<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Audit;

use OCA\Mcp\Mcp\Activity\{ActivityTarget, WriteOutcome};
use OCA\Mcp\Mcp\Activity\WriteOutcomeReader;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Psr\Log\LoggerInterface;

/**
 * Tells the administrator's audit log about each MCP write, of every account, with the public event of the server.
 *
 * The native Auditing app listens to it and keeps the line. The line has the account, the tool, its module and the
 * result, plus a confirmed target identity where available. Titles, paths, arguments and recipients are omitted. It comes after the write, so a failure here, the switch
 * that cannot be read included, is logged once and never reaches the caller.
 */
final class WriteAudit {
	/** The Auditing app fills the placeholders in order; {@see \OCA\Mcp\Mcp\Confirmation\ConfirmationAudit} has another text. */
	public const MESSAGE = 'MCP write finished for %s: tool=%s module=%s result=%s';
	public const TARGET_MESSAGE = self::MESSAGE . ' item_type=%s item_id=%s';

	/**
	 * @param WriteAuditSetting $setting administrator's switch
	 * @param WriteOutcomeReader $outcomes reads what a call left behind
	 * @param IEventDispatcher $events native event dispatcher
	 * @param LoggerInterface $logger receives only the tool and the exception class of a failed record
	 */
	public function __construct(
		private WriteAuditSetting $setting,
		private WriteOutcomeReader $outcomes,
		private IEventDispatcher $events,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param array{name: string, module: string, activityTarget?:array|false} $definition tool that ran
	 * @param string $userId account that made the write
	 * @param array<string, mixed>|\Throwable $answer result of the write, or what ended it
	 */
	public function record(array $definition, string $userId, #[\SensitiveParameter] array|\Throwable $answer): void {
		try {
			if (!$this->setting->enabled()) {
				return;
			}
			$outcome = $answer instanceof \Throwable ? $this->outcomes->failure($answer) : $this->outcomes->result($answer);
			if ($outcome === WriteOutcome::Nothing) {
				return;
			}
			$parameters = ['actor' => $userId, 'tool' => $definition['name'], 'module' => $definition['module'], 'result' => $outcome->value];
			$target = $outcome === WriteOutcome::Written && is_array($answer) ? ActivityTarget::fromAnswer($definition, $answer) : null;
			$id = $target?->auditId();
			if ($id !== null) {
				$parameters += ['item_type' => $target->kind, 'item_id' => $id];
			}
			$this->events->dispatchTyped(new CriticalActionPerformedEvent($id === null ? self::MESSAGE : self::TARGET_MESSAGE, $parameters));
		} catch (\Throwable $error) {
			try {
				$this->logger->warning('MCP write not recorded in the audit log: {tool}: {exception}', [
					'app' => 'mcp', 'tool' => $definition['name'], 'exception' => ExceptionDetails::describe($error),
				]);
			} catch (\Throwable) {
				// Even the logger can fail; the receipt of the write still goes out.
			}
		}
	}
}
