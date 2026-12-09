<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings\Integration;

use OCA\Mcp\Settings\ReadActivationNotices;
use OCP\App\Events\AppDisableEvent;
use OCP\App\Events\AppEnableEvent;
use OCP\App\Events\AppUpdateEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/** Observes completed native changes without blocking Nextcloud app management if a notice cannot be recorded. */
final class AppReadAvailabilityListener implements IEventListener {
	/**
	 * @param ReadActivationNotices $notices app audience tracking and affected users
	 * @param LoggerInterface $logger reports notice failures separately from native app management
	 */
	public function __construct(private ReadActivationNotices $notices, private LoggerInterface $logger) {}

	/** @param Event $event the native app enable, disable or update signal */
	public function handle(Event $event): void {
		if (!$event instanceof AppEnableEvent && !$event instanceof AppDisableEvent && !$event instanceof AppUpdateEvent) {
			return;
		}
		try {
			$this->notices->observe($event->getAppId(), $event instanceof AppEnableEvent, $event instanceof AppDisableEvent);
		} catch (Throwable) {
			$this->logger->warning('Could not record a default MCP read activation notice.', ['app' => 'mcp']);
		}
	}
}
