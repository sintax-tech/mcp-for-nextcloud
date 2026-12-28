<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Listener;

use OCA\Mcp\Mcp\Confirmation\ConfirmationPolicies;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/** @implements IEventListener<GroupDeletedEvent|UserDeletedEvent> */
final class ConfirmationPolicyCleanupListener implements IEventListener {
	/** @param ConfirmationPolicies $policies waiver store @param LoggerInterface $logger cleanup diagnostics */
	public function __construct(private ConfirmationPolicies $policies, private LoggerInterface $logger) {}

	/** @param Event $event native identity lifecycle event @return void */
	public function handle(Event $event): void {
		try {
			if ($event instanceof GroupDeletedEvent) {
				$this->policies->revokeForDeletedSubject($event->getGroup()->getGID(), true);
			} elseif ($event instanceof UserDeletedEvent) {
				$this->policies->revokeForDeletedSubject($event->getUser()->getUID(), false);
			}
		} catch (\Throwable $failure) {
			$this->logger->error('MCP could not revoke confirmation policies after identity deletion: {exception_class}', [
				'app' => 'mcp', 'exception_class' => $failure::class,
			]);
		}
	}
}
