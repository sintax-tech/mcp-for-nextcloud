<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Mcp\Tools\CapabilityProbe;

/**
 * Discovery-only seam for mail.reply: the unit runtime has no Mail classes, so the real probe (MailReplyProbe) is off
 * there; its version and shape checks are proven by MailReplyProbeTest and MailReplyShapeTest against the pinned record.
 */
final class MailReplyDiscoveryProbe implements CapabilityProbe {
	/** @param bool $enabled simulated reply path of the installed Mail */
	public function __construct(private bool $enabled = true) {}
	/** @return list<string> the reply key */
	public function keys(): array { return ['mail.reply']; }
	/** @param string $key requested capability @return bool explicit test state */
	public function supports(string $key): bool { return $key === 'mail.reply' && $this->enabled; }
}
