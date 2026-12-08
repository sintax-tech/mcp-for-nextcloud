<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCA\Mcp\Mcp\Tools\CapabilityProbe;

/** Discovery-only seam; native range and shape are tested against both pinned sources. */
final class NotificationsDiscoveryProbe implements CapabilityProbe {
	/** @param bool $enabled simulated read installation @param bool $dismiss simulated dismiss shape @param bool $send simulated send shape */
	public function __construct(private bool $enabled = true, private bool $dismiss = true, private bool $send = true) {}
	/** @return list<string> read key and the separate dismiss and send keys */
	public function keys(): array { return ['notifications.native', 'notifications.dismiss', 'notifications.send']; }
	/** @param string $key requested capability @return bool explicit test state */
	public function supports(string $key): bool {
		if ($key === 'notifications.native') return $this->enabled;
		if ($key === 'notifications.dismiss') return $this->enabled && $this->dismiss;
		return $key === 'notifications.send' && $this->enabled && $this->send;
	}
}
