<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Psr\Log\LoggerInterface;

/** Records admission before an effect can occur, including effects whose receipt may fail to verify. */
final class ConfirmationAudit {
	/** Where each waiver is recorded, for the guide of the tools a policy may cover. */
	public const GUIDE = 'Each waiver sends a warning to the server log. It also sends an entry to the audit log, kept only when the Auditing / Logging app is enabled and the server log accepts the Info level for it.';

	/** @param IEventDispatcher $events native audit event dispatcher @param LoggerInterface $logger Nextcloud log */
	public function __construct(private IEventDispatcher $events, private LoggerInterface $logger) {}

	/**
	 * @param string $actor authenticated user
	 * @param string $operation tool name
	 * @param string $target normalized path or recipient UID
	 * @param string $policy policy ID
	 * @return void
	 */
	public function record(string $actor, string $operation, string $target, string $policy): void {
		$context = ['actor' => $actor, 'operation' => $operation, 'target' => $target, 'policy' => $policy];
		$this->events->dispatchTyped(new CriticalActionPerformedEvent(
			'MCP confirmation waived for %s: operation=%s target=%s policy=%s',
			$context,
		));
		$this->logger->warning(
			'MCP confirmation waived before write: actor={actor} operation={operation} target={target} policy={policy}',
			['app' => 'mcp'] + $context,
		);
	}
}
