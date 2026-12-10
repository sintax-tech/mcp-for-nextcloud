<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications;

use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Modules\Notifications\Integration\McpNotifier;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsCapabilities;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/** Registers the notifier of notifications_send and the lazy surface probe; native services resolve after admission. */
final class NotificationsRegistration implements ModuleRegistration {
	/** @param IRegistrationContext $context registers the notifier of notifications_send; work classes are autowired */
	public function register(IRegistrationContext $context): void {
		$context->registerNotifierService(McpNotifier::class);
	}
	/** @return list<class-string<\OCA\Mcp\Mcp\Tools\CapabilityProbe>> installation probe */
	public function probes(): array { return [NotificationsCapabilities::class]; }
}
